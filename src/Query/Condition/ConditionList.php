<?php

declare(strict_types=1);

namespace ON\Data\Query\Condition;

use ArrayIterator;
use Countable;
use IteratorAggregate;
use ON\Data\Query\SourceMap;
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

	public function add(ConditionInterface $condition, ConditionTag $tag = ConditionTag::USER): void
	{
		$this->entries[] = new ConditionItem($condition, $tag);
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 */
	public function addAll(array $conditions, ConditionTag $tag = ConditionTag::USER): void
	{
		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $tag);
		}
	}

	/**
	 * Remove every entry with $tag, then append $conditions under $tag.
	 */
	public function replaceByTag(ConditionTag $tag, ConditionInterface ...$conditions): void
	{
		$this->removeByTag($tag);

		foreach ($conditions as $condition) {
			$this->entries[] = new ConditionItem($condition, $tag);
		}
	}

	public function removeByTag(ConditionTag $tag): void
	{
		$this->entries = array_values(array_filter(
			$this->entries,
			static fn (ConditionItem $entry): bool => ! $entry->hasTag($tag),
		));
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
	public function getByTag(ConditionTag $tag): array
	{
		$matched = [];

		foreach ($this->entries as $entry) {
			if ($entry->hasTag($tag)) {
				$matched[] = $entry->getCondition();
			}
		}

		return $matched;
	}

	/**
	 * Rebind every condition through a frozen source map.
	 */
	public function rebind(SourceMap $sources): self
	{
		$rebound = new self();

		foreach ($this->entries as $entry) {
			$rebound->entries[] = $entry->withCondition($entry->getCondition()->rebind($sources));
		}

		return $rebound;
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
