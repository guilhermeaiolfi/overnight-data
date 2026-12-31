<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use ArrayIterator;
use BackedEnum;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Query\Tag\QueryTags;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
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
	 * @var array<string, int>
	 */
	private array $aliases = [];

	private ?RepresentationSchema $projection = null;

	/** @var list<SelectionItem> Immutable items, shared by PHP until the list changes. */
	private array $resolvedEntries = [];

	/** @internal Binds this level only. Relation selections live on their own lists. */
	public function bindProjection(RepresentationSchema $schema): void
	{
		$this->projection = $schema;
		$this->resolvedEntries = $this->entries;
	}

	/** @internal */
	public function resolvedProjection(): ?RepresentationSchema
	{
		return $this->entries === $this->resolvedEntries ? $this->projection : null;
	}

	public function setDefault(SelectionItem $item): void
	{
		$this->apply([$item->withTags(SelectionTag::DEFAULT)], clearDefault: true);
	}

	public function hasDefault(): bool
	{
		return $this->hasTag(SelectionTag::DEFAULT);
	}

	public function clearDefault(): void
	{
		$this->removeByTag(SelectionTag::DEFAULT);
	}

	public function add(SelectionItem ...$items): void
	{
		if (count($items) === 1) {
			$this->insert(reset($items));

			return;
		}

		$this->apply($items);
	}

	public function replace(SelectionItem ...$items): void
	{
		$this->apply($items, replace: true);
	}

	public function merge(self $other): void
	{
		$this->apply($other->entries);
	}

	/**
	 * Stage a complete request so a conflict leaves the previous projection intact.
	 *
	 * @internal
	 * @param array<array-key, SelectionItem> $items
	 * @param (callable(self): void)|null $validate
	 */
	public function apply(array $items, bool $replace = false, bool $clearDefault = false, ?callable $validate = null): void
	{
		$pending = $replace ? new self() : clone $this;
		if ($clearDefault && ! $replace) {
			$pending->clearDefault();
		}
		foreach ($items as $item) {
			$pending->insert($item);
		}
		if ($validate !== null) {
			$validate($pending);
		}

		$this->entries = $pending->entries;
		$this->aliases = $pending->aliases;
		$this->projection = $pending->projection;
		$this->resolvedEntries = $pending->resolvedEntries;
	}

	private function insert(SelectionItem $item): void
	{
		$alias = $item->getAlias();
		if ($alias !== null) {
			$index = $this->aliases[$alias] ?? null;
			if ($index !== null) {
				$entry = $this->entries[$index];
				if (! $entry->matches($item)) {
					throw new InvalidArgumentException(sprintf("Query expression alias '%s' is already selected.", $alias));
				}
				$this->entries[$index] = $entry->merge($item);

				return;
			}
			$this->aliases[$alias] = count($this->entries);
		} else {
			foreach ($this->entries as $index => $entry) {
				if ($entry->matches($item)) {
					$this->entries[$index] = $entry->merge($item);

					return;
				}
			}
		}

		$this->entries[] = $item;
	}

	public function removeByTag(BackedEnum|string ...$patterns): void
	{
		if ($patterns === []) {
			return;
		}

		$this->detachTags(static fn (SelectionItem $entry): ?SelectionItem => $entry->withoutTags(...$patterns));
	}

	public function removeByPrefix(BackedEnum|string ...$prefixes): void
	{
		if ($prefixes === []) {
			return;
		}

		$normalized = array_map(QueryTags::normalizeTag(...), $prefixes);
		$this->detachTags(static fn (SelectionItem $entry): ?SelectionItem => $entry->withoutTagPrefix(...$normalized));
	}

	/**
	 * @param callable(SelectionItem): bool $predicate
	 */
	public function removeWhere(callable $predicate): void
	{
		$remaining = array_values(array_filter(
			$this->entries,
			static fn (SelectionItem $entry): bool => ! $predicate($entry),
		));

		if (count($remaining) === count($this->entries)) {
			return;
		}

		$this->entries = $remaining;
		$this->rebuildAliases();
	}

	/**
	 * Expand in place on the execution copy, merging overlapping explicit fields
	 * only after their own authorization. The default marker belongs to the star.
	 *
	 * @internal
	 * @param array<int, string>|null $fields
	 */
	public function expandStar(SelectQuery|RelationRef $source, ?array $fields = null): void
	{
		foreach ($this->entries as $index => $entry) {
			$expression = $entry->getExpression();
			if (! $expression instanceof StarExpression || $expression->getSource() !== $source) {
				continue;
			}

			$items = [];
			if ($entry->isDefault()) {
				$entry = $entry->withoutTags(SelectionTag::DEFAULT) ?? $entry->withTags(SelectionTag::USER);
			}
			foreach ($fields ?? $source->getCollection()->getVisibleFields() as $name) {
				$field = $source->field($name);
				if ($source instanceof RelationRef && $this->hasNamedExpression($name) && $this->getNamedExpression($name) !== $field) {
					throw new InvalidSchemaException("Representation schema already contains path '{$name}'.");
				}
				$items[] = $entry->withExpression($source instanceof RelationRef ? $field->as($name) : $field);
			}

			$entries = $this->entries;
			array_splice($entries, $index, 1, $items);
			$this->replace(...$entries);

			return;
		}
	}

	/** @internal A lone local star already has a direct SQL translation. */
	public function needsExpansion(SelectQuery $query): bool
	{
		foreach ($this->entries as $entry) {
			$expression = $entry->getExpression();
			if ($expression instanceof ValueNodeInterface) {
				return true;
			}
			if ($expression instanceof StarExpression) {
				$source = $expression->getSource();
				if ($source instanceof RelationRef || ($source === $query && count($this->entries) > 1)) {
					return true;
				}
			}
		}

		return false;
	}

	/** @internal */
	public function needsSchema(): bool
	{
		foreach ($this->aliases as $index) {
			if ($this->entries[$index]->getAliasKind() !== AliasKind::Label) {
				return true;
			}
		}

		foreach ($this->entries as $entry) {
			if ($entry->getExpression() instanceof ValueNodeInterface) {
				return true;
			}
		}

		return false;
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
			if ($entry->getTagSet()->hasPrefix($normalized)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<SelectionItem>
	 */
	public function getByTag(BackedEnum|string $pattern): array
	{
		return array_values(array_filter(
			$this->entries,
			static fn (SelectionItem $entry): bool => $entry->hasTag($pattern),
		));
	}

	/**
	 * @return list<SelectionItem>
	 */
	public function getByPrefix(BackedEnum|string $prefix): array
	{
		$normalized = QueryTags::normalizeTag($prefix);

		return array_values(array_filter(
			$this->entries,
			static fn (SelectionItem $entry): bool => $entry->getTagSet()->hasPrefix($normalized),
		));
	}

	/** @internal Rebind every reference for inspection, even when the shape is shared. */
	public function rebindFrom(self $original, SourceMap $sources): void
	{
		$items = [];
		foreach ($original->entries as $entry) {
			$items[] = $entry->rebind($sources);
		}

		$this->replace(...$items);
		$projection = $original->resolvedProjection();
		if ($projection !== null && $projection->getExpressions() === []) {
			$this->bindProjection($projection);
		}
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
		$this->projection = null;
		$this->resolvedEntries = [];
		$this->entries = [];
		$this->aliases = [];
	}

	public function getNamedExpression(string $name): ValueExpressionInterface
	{
		$value = $this->entries[$this->aliases[$name]]->getValueExpression();
		assert($value !== null);

		return $value;
	}

	public function hasNamedExpression(string $name): bool
	{
		return isset($this->aliases[$name]);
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

	private function rebuildAliases(): void
	{
		$this->aliases = [];
		foreach ($this->entries as $index => $item) {
			$alias = $item->getAlias();
			if ($alias !== null) {
				$this->aliases[$alias] = $index;
			}
		}
	}

	/**
	 * @param callable(SelectionItem): ?SelectionItem $updater
	 */
	private function detachTags(callable $updater): void
	{
		$updated = [];
		$changed = false;
		$pruned = false;

		foreach ($this->entries as $entry) {
			$next = $updater($entry);
			if ($next === null) {
				$changed = true;
				$pruned = true;

				continue;
			}

			if ($next !== $entry) {
				$changed = true;
			}

			$updated[] = $next;
		}

		if (! $changed) {
			return;
		}

		$this->entries = $updated;
		if ($pruned) {
			$this->rebuildAliases();
		}
	}
}
