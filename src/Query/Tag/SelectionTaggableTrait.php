<?php

declare(strict_types=1);

namespace ON\Data\Query\Tag;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Selection\Selection;
use ON\Data\Query\Selection\SelectionTag;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\SelectionInterface;
use ON\Data\Schema\ValueNodeInterface;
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
	 * @return array{list<array{list<ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode>, TagSet, array<string, mixed>}>, list<RelationRef>, bool}
	 */
	private function selectionBatches(array $expressions): array
	{
		[$activeTags, $activeMeta] = $this->resolveActiveSelectionContext();
		$batches = [];
		$bareRelations = [];
		$explicit = false;
		foreach ($expressions as $entry) {
			$tags = $activeTags;
			$meta = $activeMeta;
			$items = [];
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
				foreach ($entry->getItems() as $child) {
					$this->expandSelectionItem($child, $alias, $alias === null && $ownTags === null, $items, $bareRelations, $explicit);
				}
			} else {
				$this->expandSelectionItem($entry, null, true, $items, $bareRelations, $explicit);
			}
			if ($items !== []) {
				$batches[] = [$items, $tags, $meta];
			}
		}

		return [$batches, $bareRelations, $explicit];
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
