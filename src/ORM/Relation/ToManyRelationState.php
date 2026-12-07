<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;

final class ToManyRelationState implements RelationStateInterface
{
	private const LOAD_UNLOADED = 'unloaded';
	private const LOAD_PARTIAL = 'partial';
	private const LOAD_FULL = 'full';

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
	private string $loadState = self::LOAD_UNLOADED;
	/** @var array<string, RecordState> Records inserted before their primary keys were assigned. */
	private array $unkeyedRecords = [];

	/**
	 * @param list<RecordState> $items
	 */
	public function __construct(
		private readonly RecordState $owner,
		private readonly string $relationName,
		private readonly RepresentationSchema $childSchema,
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

			$key = $this->memberKey($item);
			$this->knownItems[$key] = $item;
			$this->rememberUnkeyedRecord($item, $key);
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
		RepresentationSchema $childSchema,
		array $items = [],
	): self {
		$state = new self($owner, $relationName, $childSchema, $items);
		$state->markFullyLoaded();

		return $state;
	}

	/**
	 * @param list<RecordState> $items
	 */
	public static function partial(
		RecordState $owner,
		string $relationName,
		RepresentationSchema $childSchema,
		array $items = [],
	): self {
		$state = new self($owner, $relationName, $childSchema, $items);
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

	public function getRelatedSchema(): RepresentationSchema
	{
		return $this->childSchema;
	}

	public function isUnloaded(): bool
	{
		return $this->loadState === self::LOAD_UNLOADED;
	}

	public function isPartiallyLoaded(): bool
	{
		return $this->loadState === self::LOAD_PARTIAL;
	}

	public function isFullyLoaded(): bool
	{
		return $this->loadState === self::LOAD_FULL;
	}

	public function markPartiallyLoaded(): void
	{
		if ($this->isFullyLoaded()) {
			return;
		}

		$this->loadState = self::LOAD_PARTIAL;
	}

	public function markFullyLoaded(): void
	{
		$this->loadState = self::LOAD_FULL;
	}

	public function add(RecordState $item): void
	{
		$id = $this->memberKey($item);

		unset($this->removed[$id]);

		if (array_key_exists($id, $this->knownItems)) {
			return;
		}

		$this->knownItems[$id] = $item;
		$this->rememberUnkeyedRecord($item, $id);
		if ($this->isUnloaded()) {
			$this->markPartiallyLoaded();
		}

		if (! array_key_exists($id, $this->baselineKnownItems)) {
			$this->added[$id] = $item;
		}
	}

	public function remove(RecordState $item): void
	{
		$id = $this->memberKey($item);
		$isKnown = array_key_exists($id, $this->knownItems);

		if ($isKnown) {
			unset($this->knownItems[$id]);
		}

		if (array_key_exists($id, $this->added)) {
			unset($this->added[$id], $this->unkeyedRecords[$id]);

			return;
		}

		$this->removed[$id] = $item;
		$this->rememberUnkeyedRecord($item, $id);
	}

	public function contains(RecordState $item): bool
	{
		return array_key_exists($this->memberKey($item), $this->knownItems);
	}

	/** A generated key can become available while its record is already in this relation. */
	private function memberKey(RecordState $item): string
	{
		$key = RelationMemberIdentity::key($item);
		if ($item->hasKey()) {
			foreach ($this->unkeyedRecords as $storedKey => $member) {
				if (RelationMemberIdentity::same($member, $item)) {
					return $storedKey;
				}
			}
		}

		return $key;
	}

	private function rememberUnkeyedRecord(RecordState $item, string $key): void
	{
		if (! $item->hasKey()) {
			$this->unkeyedRecords[$key] = $item;
		}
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

			$nextKeys[$this->memberKey($item)] = true;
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

			$key = $this->memberKey($item);
			$loaded[$key] = $item;
			$this->rememberUnkeyedRecord($item, $key);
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
		if ($this->unkeyedRecords !== []) {
			$members = $this->knownItems;
			$this->knownItems = $this->unkeyedRecords = [];
			foreach ($members as $member) {
				$key = RelationMemberIdentity::key($member);
				$this->knownItems[$key] = $member;
				$this->rememberUnkeyedRecord($member, $key);
			}
		}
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
		$filterMap($this->unkeyedRecords);

		if ($removedAny && $downgradeLoadKnowledge && $this->isFullyLoaded()) {
			$this->loadState = $this->knownItems === [] ? self::LOAD_UNLOADED : self::LOAD_PARTIAL;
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
}
