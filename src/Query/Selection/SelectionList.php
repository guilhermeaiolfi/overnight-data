<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use ArrayIterator;
use BackedEnum;
use Countable;
use InvalidArgumentException;
use IteratorAggregate;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\SourceMap;
use ON\Data\Query\Tag\QueryTags;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use ON\Database\Query\Tag\TagSet;
use Throwable;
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
	 * @var array<string, AliasedExpression>
	 */
	private array $namedExpressions = [];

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

	public function setDefault(ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode $expression): SelectionItem
	{
		$this->clearDefault();

		$item = new SelectionItem($expression, tags: SelectionTag::DEFAULT);
		$this->appendItem($item);

		return $item;
	}

	public function hasDefault(): bool
	{
		return $this->hasTag(SelectionTag::DEFAULT);
	}

	public function clearDefault(): void
	{
		$this->removeByTag(SelectionTag::DEFAULT);
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet|null $tags
	 * @param array<string, mixed> $meta
	 */
	public function add(
		ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode $expression,
		bool $default = false,
		BackedEnum|string|array|TagSet|null $tags = null,
		array $meta = [],
	): SelectionItem {
		$resolvedTags = $tags !== null
			? QueryTags::of($tags)
			: TagSet::of($default ? SelectionTag::DEFAULT : SelectionTag::USER);

		foreach ($this->entries as $index => $entry) {
			if (! $this->expressionsMatch($entry->getExpression(), $expression)) {
				continue;
			}

			return $this->entries[$index] = $this->mergeEntry($entry, $expression, $resolvedTags, $meta);
		}

		if ($expression instanceof AliasedExpression && isset($this->namedExpressions[$expression->getAlias()])) {
			throw new InvalidArgumentException(sprintf("Query expression alias '%s' is already selected.", $expression->getAlias()));
		}

		$item = new SelectionItem($expression, tags: $resolvedTags, meta: $meta);
		$this->appendItem($item);

		return $item;
	}

	public function addItem(SelectionItem $item): SelectionItem
	{
		return $this->add(
			$item->getExpression(),
			tags: $item->getTagSet(),
			meta: $item->getMeta(),
		);
	}

	/**
	 * @param list<ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode> $expressions
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 * @param array<string, mixed> $meta
	 */
	public function addAll(
		array $expressions,
		BackedEnum|string|array|TagSet $tags = SelectionTag::USER,
		array $meta = [],
	): void {
		$resolvedTags = QueryTags::of($tags);
		$incomingAliases = [];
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
		}

		foreach ($expressions as $expression) {
			$matched = false;

			foreach ($pendingEntries as $index => $entry) {
				if (! $this->expressionsMatch($entry->getExpression(), $expression)) {
					continue;
				}

				$pendingEntries[$index] = $this->mergeEntry($entry, $expression, $resolvedTags, $meta);
				$matched = true;

				break;
			}

			if (! $matched) {
				$pendingEntries[] = new SelectionItem($expression, tags: $resolvedTags, meta: $meta);
			}
		}

		$this->entries = $pendingEntries;
		$this->rebuildNamedExpressions();
	}

	/**
	 * Atomically apply multiple tagged expression batches (optionally replacing or clearing defaults).
	 *
	 * @internal
	 * @param list<array{0: list<ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode>, 1: TagSet, 2: array<string, mixed>}> $batches
	 */
	public function applyBatches(array $batches, bool $replace = false, bool $clearDefault = false): void
	{
		$snapshot = $this->entries;
		$snapshotNamed = $this->namedExpressions;
		$snapshotProjection = $this->projection;
		$snapshotResolved = $this->resolvedEntries;

		try {
			if ($replace) {
				$this->clear();
			} elseif ($clearDefault) {
				$this->clearDefault();
			}

			foreach ($batches as [$expressions, $tags, $meta]) {
				if ($expressions !== []) {
					$this->addAll($expressions, $tags, $meta);
				}
			}
		} catch (Throwable $error) {
			$this->entries = $snapshot;
			$this->namedExpressions = $snapshotNamed;
			$this->projection = $snapshotProjection;
			$this->resolvedEntries = $snapshotResolved;

			throw $error;
		}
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
		$this->rebuildNamedExpressions();
	}

	/** @internal */
	public function hasObjectSelections(): bool
	{
		foreach ($this->entries as $entry) {
			if ($entry->getExpression() instanceof ObjectNode) {
				return true;
			}
		}

		return false;
	}

	/** @internal */
	public function hasRelationContributions(): bool
	{
		foreach ($this->entries as $entry) {
			if ($entry->getExpression() instanceof AbstractRelationNode) {
				return true;
			}
		}

		return false;
	}

	/** @internal */
	public function hasGroupedSelections(): bool
	{
		foreach ($this->namedExpressions as $expression) {
			if ($expression->isPath()) {
				return true;
			}
		}

		return $this->hasObjectSelections();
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
			static fn (SelectionItem $entry): bool => QueryTags::hasPrefix($entry->getTagSet(), $normalized),
		));
	}

	public function replace(ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode ...$expressions): void
	{
		$this->clear();
		if ($expressions !== []) {
			$this->addAll(array_values($expressions));
		}
	}

	public function merge(self $other): void
	{
		foreach ($other->getAll() as $selection) {
			$this->addItem($selection);
		}
	}

	public function projectTo(SourceMap $sources): self
	{
		$projected = new self();
		$projected->rebindFrom($this, $sources);

		return $projected;
	}

	/** @internal Rebind every reference for inspection, even when the shape is shared. */
	public function rebindFrom(self $original, SourceMap $sources): void
	{
		$this->clear();

		foreach ($original->entries as $entry) {
			$this->add(
				$entry->getProjectedExpression($sources),
				tags: $entry->getTagSet(),
				meta: $entry->getMeta(),
			);
		}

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
		$this->namedExpressions = [];
	}

	public function getNamedExpression(string $name): ValueExpressionInterface
	{
		return $this->namedExpressions[$name]->getExpression();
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
		ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode $left,
		ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode $right,
	): bool {
		if ($left instanceof AliasedExpression || $right instanceof AliasedExpression) {
			return $left instanceof AliasedExpression
				&& $right instanceof AliasedExpression
				&& $left->getAlias() === $right->getAlias()
				&& $left->getExpression() === $right->getExpression();
		}

		if ($left instanceof ComputedNode && $right instanceof ComputedNode) {
			return $left->getPath() === $right->getPath()
				&& $left->getComputed()::class === $right->getComputed()::class
				&& $left->getComputed() == $right->getComputed()
				&& $left->isWritable() === $right->isWritable()
				&& $left->getInputs() == $right->getInputs()
				&& $left->getOutputs() == $right->getOutputs();
		}

		if ($left instanceof ObjectNode && $right instanceof ObjectNode) {
			return $left->getPath() === $right->getPath() && $left == $right;
		}

		if ($left instanceof AbstractRelationNode && $right instanceof AbstractRelationNode) {
			return $left == $right;
		}

		return $left === $right;
	}

	private function appendItem(SelectionItem $item): void
	{
		$this->entries[] = $item;
		$expression = $item->getExpression();

		if ($expression instanceof AliasedExpression) {
			$this->namedExpressions[$expression->getAlias()] = $expression;
		}
	}

	private function findMatchingEntry(ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode $expression): ?SelectionItem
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
				$this->namedExpressions[$expression->getAlias()] = $expression;
			}
		}
	}

	/**
	 * @param array<string, mixed> $meta
	 */
	private function mergeEntry(
		SelectionItem $entry,
		ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode $expression,
		TagSet $incomingTags,
		array $meta,
	): SelectionItem {
		$currentTags = $entry->getTagSet();
		if ($entry->isDefault() && ! $incomingTags->hasTag(SelectionTag::DEFAULT)) {
			$withoutDefault = QueryTags::without($currentTags, SelectionTag::DEFAULT);
			$mergedTags = $withoutDefault !== null ? QueryTags::withAdded($withoutDefault, $incomingTags) : $incomingTags;
			$targetExpression = $expression;
		} else {
			$mergedTags = QueryTags::withAdded($currentTags, $incomingTags);
			$targetExpression = $entry->getExpression();
		}

		$mergedMeta = array_merge($entry->getMeta(), $meta);
		if (QueryTags::equals($mergedTags, $currentTags) && $mergedMeta === $entry->getMeta() && $targetExpression === $entry->getExpression()) {
			return $entry;
		}

		return new SelectionItem($targetExpression, tags: $mergedTags, meta: $mergedMeta);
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
			$this->rebuildNamedExpressions();
		}
	}
}
