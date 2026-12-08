<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use ArrayIterator;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\SourceMap;
use Traversable;

/**
 * @implements IteratorAggregate<int, SelectionItem>
 */
final class SelectionList implements IteratorAggregate, Countable
{
	/**
	 * @var list<SelectionItem>
	 */
	private array $entries = [];

	/**
	 * @var array<string, ValueExpressionInterface>
	 */
	private array $namedExpressions = [];

	public function setDefault(ValueExpressionInterface|AliasedExpression|StarExpression $expression): SelectionItem
	{
		$this->clearDefault();

		$item = new SelectionItem($expression, default: true);
		$this->appendItem($item);

		return $item;
	}

	public function hasDefault(): bool
	{
		foreach ($this->entries as $entry) {
			if ($entry->isDefault()) {
				return true;
			}
		}

		return false;
	}

	public function clearDefault(): void
	{
		$remaining = array_values(array_filter(
			$this->entries,
			static fn (SelectionItem $entry): bool => ! $entry->isDefault(),
		));

		if (count($remaining) === count($this->entries)) {
			return;
		}

		$this->entries = $remaining;
		$this->rebuildNamedExpressions();
	}

	public function add(
		ValueExpressionInterface|AliasedExpression|StarExpression $expression,
		bool $default = false,
	): SelectionItem {
		foreach ($this->entries as $index => $entry) {
			if (! $this->expressionsMatch($entry->getExpression(), $expression)) {
				continue;
			}

			if ($entry->isDefault() && ! $default) {
				return $this->entries[$index] = new SelectionItem($expression, default: false);
			}

			return $entry;
		}

		if ($expression instanceof AliasedExpression && isset($this->namedExpressions[$expression->getAlias()])) {
			throw new InvalidArgumentException(sprintf("Query expression alias '%s' is already selected.", $expression->getAlias()));
		}

		$item = new SelectionItem($expression, $default);
		$this->appendItem($item);

		return $item;
	}

	/**
	 * @param list<ValueExpressionInterface|AliasedExpression|StarExpression> $expressions
	 */
	public function addAll(array $expressions): void
	{
		$incomingAliases = [];
		$incomingExpressions = [];
		$pendingEntries = $this->entries;

		foreach ($expressions as $expression) {
			if (! $expression instanceof AliasedExpression) {
				continue;
			}

			$alias = $expression->getAlias();
			$matchingEntry = $this->findMatchingEntry($expression);

			if (
				(isset($this->namedExpressions[$alias]) && $matchingEntry === null)
				|| isset($incomingAliases[$alias])
			) {
				throw new InvalidArgumentException(sprintf("Query expression alias '%s' is already selected.", $alias));
			}

			$incomingAliases[$alias] = true;
			$incomingExpressions[$alias] = $expression->getExpression();
		}

		foreach ($expressions as $expression) {
			$matched = false;

			foreach ($pendingEntries as $index => $entry) {
				if (! $this->expressionsMatch($entry->getExpression(), $expression)) {
					continue;
				}

				if ($entry->isDefault()) {
					$pendingEntries[$index] = new SelectionItem($expression, default: false);
				}

				$matched = true;

				break;
			}

			if (! $matched) {
				$pendingEntries[] = new SelectionItem($expression, default: false);
			}
		}

		$this->entries = $pendingEntries;
		$this->rebuildNamedExpressions();

		foreach ($incomingExpressions as $alias => $expression) {
			$this->namedExpressions[$alias] = $expression;
		}
	}

	public function replace(ValueExpressionInterface|AliasedExpression|StarExpression ...$expressions): void
	{
		$this->clear();
		if ($expressions !== []) {
			$this->addAll(array_values($expressions));
		}
	}

	public function merge(self $other): void
	{
		foreach ($other->getAll() as $selection) {
			$this->add($selection->getExpression(), $selection->isDefault());
		}
	}

	public function projectTo(SourceMap $sources): self
	{
		$projected = new self();

		foreach ($this->entries as $entry) {
			$projected->add(
				$entry->getProjectedExpression($sources),
				$entry->isDefault(),
			);
		}

		return $projected;
	}

	/**
	 * @return list<SelectionItem>
	 */
	public function getAll(): array
	{
		return $this->entries;
	}

	public function clear(): void
	{
		$this->entries = [];
		$this->namedExpressions = [];
	}

	public function getNamedExpression(string $name): ValueExpressionInterface
	{
		return $this->namedExpressions[$name];
	}

	public function hasNamedExpression(string $name): bool
	{
		return isset($this->namedExpressions[$name]);
	}

	public function count(): int
	{
		return count($this->entries);
	}

	/**
	 * @return Traversable<int, SelectionItem>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->entries);
	}

	private function expressionsMatch(
		ValueExpressionInterface|AliasedExpression|StarExpression $left,
		ValueExpressionInterface|AliasedExpression|StarExpression $right,
	): bool {
		if ($left instanceof AliasedExpression || $right instanceof AliasedExpression) {
			return $left instanceof AliasedExpression
				&& $right instanceof AliasedExpression
				&& $left->getAlias() === $right->getAlias()
				&& $left->getExpression() === $right->getExpression();
		}

		return $left === $right;
	}

	private function appendItem(SelectionItem $item): void
	{
		$this->entries[] = $item;
		$expression = $item->getExpression();

		if ($expression instanceof AliasedExpression) {
			$this->namedExpressions[$expression->getAlias()] = $expression->getExpression();
		}
	}

	private function findMatchingEntry(ValueExpressionInterface|AliasedExpression|StarExpression $expression): ?SelectionItem
	{
		foreach ($this->entries as $entry) {
			if ($this->expressionsMatch($entry->getExpression(), $expression)) {
				return $entry;
			}
		}

		return null;
	}

	private function rebuildNamedExpressions(): void
	{
		$this->namedExpressions = [];

		foreach ($this->entries as $entry) {
			$expression = $entry->getExpression();
			if ($expression instanceof AliasedExpression) {
				$this->namedExpressions[$expression->getAlias()] = $expression->getExpression();
			}
		}
	}
}
