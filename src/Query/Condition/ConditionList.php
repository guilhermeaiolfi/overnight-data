<?php

declare(strict_types=1);

namespace ON\Data\Query\Condition;

use ArrayIterator;
use BackedEnum;
use Countable;
use IteratorAggregate;
use ON\Data\Query\SourceMap;
use ON\Data\Query\Tag\QueryTags;
use ON\Database\Query\Tag\TagSet;
use Traversable;

/**
 * @implements IteratorAggregate<int, ConditionItem>
 */
final class ConditionList implements IteratorAggregate, Countable
{
	/**
	 * @var list<ConditionItem>
	 */
	private array $entries = [];

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function add(
		ConditionInterface $condition,
		BackedEnum|string|array|TagSet $tags = ConditionTag::USER,
		array $meta = [],
	): void {
		$this->entries[] = new ConditionItem($condition, $tags, $meta);
	}

	public function addItem(ConditionItem $item): void
	{
		$this->entries[] = $item;
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function addAll(
		array $conditions,
		BackedEnum|string|array|TagSet $tags = ConditionTag::USER,
		array $meta = [],
	): void {
		$tagSet = QueryTags::of($tags);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $tagSet, $meta);
		}
	}

	/**
	 * Remove every entry matching $tag, then append $conditions under $tag.
	 */
	public function replaceByTag(BackedEnum|string $tag, ConditionInterface ...$conditions): void
	{
		$normalized = QueryTags::normalizeTag($tag);
		$this->removeByTag($normalized);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $normalized);
		}
	}

	/**
	 * Remove every entry under $prefix, then append $conditions under $prefix.
	 */
	public function replaceByPrefix(BackedEnum|string $prefix, ConditionInterface ...$conditions): void
	{
		$normalized = QueryTags::normalizeTag($prefix);
		$this->removeByPrefix($normalized);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $normalized);
		}
	}

	public function removeByTag(BackedEnum|string ...$patterns): void
	{
		if ($patterns === []) {
			return;
		}

		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $entry->hasAnyTag(...$patterns),
		));
	}

	public function removeByAllTags(BackedEnum|string ...$patterns): void
	{
		if ($patterns === []) {
			return;
		}

		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $entry->hasAllTags(...$patterns),
		));
	}

	public function removeByPrefix(BackedEnum|string ...$prefixes): void
	{
		if ($prefixes === []) {
			return;
		}

		$normalized = array_map(QueryTags::normalizeTag(...), $prefixes);
		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! QueryTags::hasAnyPrefix($entry->getTagSet(), ...$normalized),
		));
	}

	/**
	 * @param callable(ConditionItem): bool $predicate
	 */
	public function removeWhere(callable $predicate): void
	{
		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $predicate($entry),
		));
	}

	public function hasTag(BackedEnum|string $pattern): bool
	{
		foreach ($this->entries as $entry) {
			if ($entry->hasTag($pattern)) {
				return true;
			}
		}

		return false;
	}

	public function hasPrefix(BackedEnum|string $prefix): bool
	{
		$normalized = QueryTags::normalizeTag($prefix);

		foreach ($this->entries as $entry) {
			if (QueryTags::hasPrefix($entry->getTagSet(), $normalized)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getAll(): array
	{
		return array_map(
			static fn (ConditionItem $entry): ConditionInterface => $entry->getCondition(),
			$this->entries,
		);
	}

	/**
	 * @return list<ConditionItem>
	 */
	public function getItems(): array
	{
		return $this->entries;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getByTag(BackedEnum|string $pattern): array
	{
		$matched = [];

		foreach ($this->entries as $entry) {
			if ($entry->hasTag($pattern)) {
				$matched[] = $entry->getCondition();
			}
		}

		return $matched;
	}

	/**
	 * @return list<ConditionItem>
	 */
	public function getItemsByTag(BackedEnum|string $pattern): array
	{
		return array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => $entry->hasTag($pattern),
		));
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getByPrefix(BackedEnum|string $prefix): array
	{
		$normalized = QueryTags::normalizeTag($prefix);
		$matched = [];

		foreach ($this->entries as $entry) {
			if (QueryTags::hasPrefix($entry->getTagSet(), $normalized)) {
				$matched[] = $entry->getCondition();
			}
		}

		return $matched;
	}

	/**
	 * @return list<ConditionItem>
	 */
	public function getItemsByPrefix(BackedEnum|string $prefix): array
	{
		$normalized = QueryTags::normalizeTag($prefix);

		return array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => QueryTags::hasPrefix($entry->getTagSet(), $normalized),
		));
	}

	/**
	 * @param callable(ConditionItem): ConditionItem $mapper
	 */
	public function map(callable $mapper): self
	{
		$mapped = new self();

		foreach ($this->entries as $entry) {
			$mapped->entries[] = $mapper($entry);
		}

		return $mapped;
	}

	/**
	 * Rebind every condition through a frozen source map.
	 */
	public function rebind(SourceMap $sources): self
	{
		return $this->map(
			static fn (ConditionItem $entry): ConditionItem => $entry->withCondition(
				$entry->getCondition()->rebind($sources),
			),
		);
	}

	public function clear(): void
	{
		$this->entries = [];
	}

	public function count(): int
	{
		return count($this->entries);
	}

	/**
	 * @return Traversable<int, ConditionItem>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->entries);
	}
}
