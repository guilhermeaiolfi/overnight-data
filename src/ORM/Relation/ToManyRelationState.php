<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use Closure;
use ON\Data\ORM\CheckpointableInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\Schema\RelationLoadKnowledge;

final class ToManyRelationState implements RelationStateInterface, CheckpointableInterface
{
	use MemberWrites;

	/**
	 * Known in-memory relation members. This may be only a partial view of the
	 * database relation when the collection is unloaded or partially loaded.
	 *
	 * @var array<string, RecordState>
	 */
	private array $knownItems = [];
	/** @var array<string, RecordState> */
	private array $baselineKnownItems = [];
	/** @var array<string, RecordState> */
	private array $added = [];
	/** @var array<string, RecordState> */
	private array $removed = [];
	private RelationLoadKnowledge $loadKnowledge = RelationLoadKnowledge::Unknown;

	/**
	 * @param list<RecordState> $items
	 */
	public function __construct(
		private readonly RecordState $owner,
		private readonly string $relationName,
		array $items = [],
	) {
		if (trim($relationName) === '') {
			throw new StateException('To-many relation name cannot be empty.');
		}

		foreach ($items as $item) {
			if (! $item instanceof RecordState) {
				throw new StateException(sprintf(
					"To-many relation '%s' can only contain RecordState instances.",
					$relationName
				));
			}

			$this->knownItems[$item->getStateHash()] = $item;
		}

		$this->baselineKnownItems = $this->knownItems;
		if ($this->knownItems !== []) {
			$this->markPartiallyLoaded();
		}
	}

	/**
	 * @param list<RecordState> $items
	 */
	public static function full(
		RecordState $owner,
		string $relationName,
		array $items = [],
	): self {
		$state = new self($owner, $relationName, $items);
		$state->markFullyLoaded();

		return $state;
	}

	/**
	 * @param list<RecordState> $items
	 */
	public static function partial(
		RecordState $owner,
		string $relationName,
		array $items = [],
	): self {
		$state = new self($owner, $relationName, $items);
		$state->markPartiallyLoaded();

		return $state;
	}

	public function getOwner(): RecordState
	{
		return $this->owner;
	}

	public function getRelationName(): string
	{
		return $this->relationName;
	}

	public function getLoadKnowledge(): RelationLoadKnowledge
	{
		return $this->loadKnowledge;
	}

	public function isUnloaded(): bool
	{
		return $this->loadKnowledge === RelationLoadKnowledge::Unknown;
	}

	public function isPartiallyLoaded(): bool
	{
		return $this->loadKnowledge === RelationLoadKnowledge::Partial;
	}

	public function isFullyLoaded(): bool
	{
		return $this->loadKnowledge === RelationLoadKnowledge::Full;
	}

	public function markPartiallyLoaded(): void
	{
		if ($this->isFullyLoaded()) {
			return;
		}

		$this->loadKnowledge = RelationLoadKnowledge::Partial;
	}

	public function markFullyLoaded(): void
	{
		$this->loadKnowledge = RelationLoadKnowledge::Full;
	}

	public function add(RecordState $item): void
	{
		$id = $item->getStateHash();

		unset($this->removed[$id]);

		if (array_key_exists($id, $this->knownItems)) {
			return;
		}

		$this->knownItems[$id] = $item;
		if ($this->isUnloaded()) {
			$this->markPartiallyLoaded();
		}

		if (! array_key_exists($id, $this->baselineKnownItems)) {
			$this->added[$id] = $item;
		}
	}

	public function remove(RecordState $item): void
	{
		$id = $item->getStateHash();
		unset($this->memberWrites[$id]);
		$isKnown = array_key_exists($id, $this->knownItems);

		if ($isKnown) {
			unset($this->knownItems[$id]);
		}

		if (array_key_exists($id, $this->added)) {
			unset($this->added[$id]);

			return;
		}

		$this->removed[$id] = $item;
	}

	public function contains(RecordState $item): bool
	{
		return array_key_exists($item->getStateHash(), $this->knownItems);
	}

	public function hasBaselineItem(RecordState $item): bool
	{
		return array_key_exists($item->getStateHash(), $this->baselineKnownItems);
	}

	/**
	 * @return list<RecordState>
	 */
	public function getItems(): array
	{
		return array_values($this->knownItems);
	}

	/**
	 * @return list<RecordState>
	 */
	public function getBaselineItems(): array
	{
		return array_values($this->baselineKnownItems);
	}

	/**
	 * @param list<RecordState> $items
	 */
	public function replace(array $items): void
	{
		if (! $this->isFullyLoaded()) {
			throw new StateException(sprintf(
				"Cannot replace relation '%s' on collection '%s' because it is not fully loaded.",
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}

		$nextKeys = [];
		foreach ($items as $item) {
			if (! $item instanceof RecordState) {
				throw new StateException(sprintf(
					"To-many relation '%s' can only contain RecordState instances.",
					$this->relationName,
				));
			}

			$nextKeys[$item->getStateHash()] = true;
			$this->add($item);
		}

		foreach ($this->knownItems as $key => $known) {
			if (! isset($nextKeys[$key])) {
				$this->remove($known);
			}
		}
	}

	/**
	 * @param list<RecordState> $items
	 */
	public function mergeBaseline(array $items, RelationLoadKnowledge $knowledge): void
	{
		if ($knowledge === RelationLoadKnowledge::Unknown) {
			return;
		}
		if ($this->isFullyLoaded() && ($knowledge === RelationLoadKnowledge::Partial || $this->hasChanges())) {
			return;
		}

		$loaded = [];
		foreach ($items as $item) {
			if (! $item instanceof RecordState) {
				throw new StateException(sprintf(
					"To-many relation '%s' can only contain RecordState instances.",
					$this->relationName,
				));
			}

			$loaded[$item->getStateHash()] = $item;
		}

		if ($knowledge === RelationLoadKnowledge::Full) {
			$this->baselineKnownItems = $loaded;
			foreach (array_keys($loaded) as $key) {
				unset($this->added[$key]);
			}

			$known = $loaded;
			foreach (array_keys($this->removed) as $key) {
				unset($known[$key]);
			}
			foreach ($this->added as $key => $item) {
				$known[$key] = $item;
			}
			$this->knownItems = $known;
			$this->markFullyLoaded();

			return;
		}

		foreach ($loaded as $key => $item) {
			$this->baselineKnownItems[$key] = $item;
			unset($this->added[$key]);
			if (! array_key_exists($key, $this->removed)) {
				$this->knownItems[$key] = $item;
			}
		}

		$this->markPartiallyLoaded();
	}

	/**
	 * @return list<RecordState>
	 */
	public function getAdded(): array
	{
		return array_values($this->added);
	}

	/**
	 * @return list<RecordState>
	 */
	public function getRemoved(): array
	{
		return array_values($this->removed);
	}

	public function hasChanges(): bool
	{
		return $this->added !== [] || $this->removed !== [];
	}

	public function clearChanges(): void
	{
		$this->added = [];
		$this->removed = [];
		$this->baselineKnownItems = $this->knownItems;
	}

	/**
	 * Remove deleted or evicted records from known state and baselines.
	 *
	 * @param array<string, true> $stateHashes
	 * @internal
	 */
	public function purgeRecords(array $stateHashes, bool $downgradeLoadKnowledge = false): void
	{
		if ($stateHashes === []) {
			return;
		}

		$this->memberWrites = array_diff_key($this->memberWrites, $stateHashes);
		$removedAny = false;
		$filterMap = static function (array &$map) use ($stateHashes, &$removedAny): void {
			foreach ($map as $key => $item) {
				if (isset($stateHashes[$item->getStateHash()])) {
					unset($map[$key]);
					$removedAny = true;
				}
			}
		};

		$filterMap($this->knownItems);
		$filterMap($this->baselineKnownItems);
		$filterMap($this->added);
		$filterMap($this->removed);

		if ($removedAny && $downgradeLoadKnowledge && $this->isFullyLoaded()) {
			$this->loadKnowledge = $this->knownItems === []
				? RelationLoadKnowledge::Unknown
				: RelationLoadKnowledge::Partial;
		}
	}

	public function countKnown(): int
	{
		return count($this->knownItems);
	}

	public function isEmptyKnown(): bool
	{
		return $this->knownItems === [];
	}

	/**
	 * @internal
	 * @return Closure(): void
	 */
	public function checkpoint(): Closure
	{
		$knownItems = $this->knownItems;
		$baselineKnownItems = $this->baselineKnownItems;
		$added = $this->added;
		$removed = $this->removed;
		$loadKnowledge = $this->loadKnowledge;

		$memberWrites = $this->memberWrites;

		return function () use ($memberWrites, $knownItems, $baselineKnownItems, $added, $removed, $loadKnowledge): void {
			$this->memberWrites = $memberWrites;
			$this->knownItems = $knownItems;
			$this->baselineKnownItems = $baselineKnownItems;
			$this->added = $added;
			$this->removed = $removed;
			$this->loadKnowledge = $loadKnowledge;
		};
	}
}
