<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Schema\SchemaQueryBuilder;
use ON\Data\Query\Selection\Selection;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\Selection\SelectionTag;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\SelectionInterface;
use ON\Database\Query\Tag\TagSet;

trait SelectionTaggableTrait
{
	/**
	 * @var list<array{tags: TagSet, meta: array<string, mixed>}>
	 */
	private array $selectionTagStack = [];

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param callable(static): mixed $callback
	 * @param array<string, mixed> $meta
	 */
	public function withSelectionTags(
		BackedEnum|string|array|TagSet $tags,
		callable $callback,
		array $meta = [],
	): static {
		$resolvedTags = QueryTags::of($tags);
		$resolvedMeta = $meta;

		if ($this->selectionTagStack !== []) {
			$parent = $this->selectionTagStack[array_key_last($this->selectionTagStack)];
			$resolvedTags = QueryTags::withAdded($parent['tags'], $resolvedTags);
			$resolvedMeta = array_merge($parent['meta'], $meta);
		}

		$this->selectionTagStack[] = [
			'tags' => $resolvedTags,
			'meta' => $resolvedMeta,
		];

		try {
			$callback($this);
		} finally {
			array_pop($this->selectionTagStack);
		}

		return $this;
	}

	public function withoutSelectionTag(BackedEnum|string ...$patterns): static
	{
		$this->selections->removeByTag(...$patterns);

		return $this;
	}

	public function withoutSelectionPrefix(BackedEnum|string ...$prefixes): static
	{
		$this->selections->removeByPrefix(...$prefixes);

		return $this;
	}

	public function hasSelectionTag(BackedEnum|string $pattern): bool
	{
		return $this->selections->hasTag($pattern);
	}

	public function hasSelectionPrefix(BackedEnum|string $prefix): bool
	{
		return $this->selections->hasPrefix($prefix);
	}

	/**
	 * Expand each wrapper atomically under the current tag scope. A request can
	 * explicitly replace the default star even when it contributes no items.
	 *
	 * @param list<string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|DeferredRef|SelectionInterface|Selection> $expressions
	 * @return array{list<SelectionItem>, list<RelationRef>, bool}
	 */
	private function selectionItems(array $expressions): array
	{
		[$activeTags, $activeMeta] = $this->resolveActiveSelectionContext();
		$items = [];
		$bareRelations = [];
		$explicit = false;
		foreach ($expressions as $entry) {
			$tags = $activeTags;
			$meta = $activeMeta;
			$alias = $ownTags = null;
			if ($entry instanceof Selection) {
				if ($entry->getSource() !== $this) {
					throw new InvalidArgumentException('Selection wrapper belongs to a different query level.');
				}
				$ownTags = $entry->getTagSet();
				if ($ownTags !== null) {
					$tags = $this->selectionTagStack === [] ? $ownTags : QueryTags::withAdded($activeTags, $ownTags);
				}
				$meta = array_merge($meta, $entry->getMeta());
				$alias = $entry->getAlias();
			}

			foreach ($entry instanceof Selection ? $entry->getItems() : [$entry] as $expression) {
				if (is_string($expression)) {
					$expression = $this->resolveSelectionPath($expression);
				}
				if ($expression instanceof RelationRef) {
					if ($alias !== null || $ownTags !== null) {
						throw new InvalidArgumentException('Bare relation references cannot be aliased or tagged with selection(); use a RelationSelection or SelectionInterface.');
					}
					if ($expression->getQuery() !== $this->getQuery()) {
						throw RelationSelectionException::foreignQueryRelation($expression, $this->getQuery());
					}
					$bareRelations[] = $expression;

					continue;
				}

				$explicit = true;
				if ($expression instanceof SelectionInterface) {
					array_push($items, ...SchemaQueryBuilder::compileSelection($this, $expression, $alias, $tags, $meta));
				} else {
					$items[] = SelectionItem::fromExpression($this, $expression, $alias, $tags, $meta);
				}
			}
		}

		return [$items, $bareRelations, $explicit];
	}

	/**
	 * @return array{0: TagSet, 1: array<string, mixed>}
	 */
	private function resolveActiveSelectionContext(): array
	{
		if ($this->selectionTagStack !== []) {
			$frame = $this->selectionTagStack[array_key_last($this->selectionTagStack)];

			return [$frame['tags'], $frame['meta']];
		}

		return [TagSet::of(SelectionTag::USER), []];
	}
}
