<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Tag\QueryTags;
use ON\Data\Schema\SelectionInterface;
use ON\Database\Query\Tag\TagSet;

/**
 * Immutable fluent wrapper applying an alias, tags, and metadata to one or more
 * selection items authored on a {@see SelectQuery} or {@see RelationRef}.
 */
final readonly class Selection
{
	/**
	 * @param non-empty-list<string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|DeferredRef|SelectionInterface> $items
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		private SelectQuery|RelationRef $source,
		private array $items,
		private ?string $alias = null,
		private ?TagSet $tags = null,
		private array $meta = [],
	) {
		if ($items === []) {
			throw new InvalidArgumentException('Selection requires at least one item.');
		}
		if ($alias !== null) {
			if ($alias === '') {
				throw new InvalidArgumentException('Selection alias cannot be empty.');
			}
			if (count($items) !== 1) {
				throw new InvalidArgumentException('Selection::as() requires a single selection item.');
			}
		}
	}

	public function as(string $alias): self
	{
		if ($alias === '') {
			throw new InvalidArgumentException('Selection::as() requires a non-empty alias.');
		}
		if (count($this->items) !== 1) {
			throw new InvalidArgumentException('Selection::as() can only be used on a single selection item.');
		}

		return new self($this->source, $this->items, $alias, $this->tags, $this->meta);
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function tag(BackedEnum|string|array|TagSet $tags, array $meta = []): self
	{
		$normalized = QueryTags::of($tags);
		$mergedTags = $this->tags === null ? $normalized : QueryTags::withAdded($this->tags, $normalized);
		$mergedMeta = $meta === [] ? $this->meta : array_merge($this->meta, $meta);

		return new self($this->source, $this->items, $this->alias, $mergedTags, $mergedMeta);
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	public function meta(array $meta): self
	{
		return new self($this->source, $this->items, $this->alias, $this->tags, array_merge($this->meta, $meta));
	}

	public function getSource(): SelectQuery|RelationRef
	{
		return $this->source;
	}

	/**
	 * @return non-empty-list<string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|DeferredRef|SelectionInterface>
	 */
	public function getItems(): array
	{
		return $this->items;
	}

	public function getAlias(): ?string
	{
		return $this->alias;
	}

	public function getTagSet(): ?TagSet
	{
		return $this->tags;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getMeta(): array
	{
		return $this->meta;
	}
}
