<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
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
	private bool $explicitlyEdited = false;
	/** @var array<string, true> Record-backed adds (e.g. flat create) kept out of DTO diff removal. */
	private array $recordBackedPendingAdds = [];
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
					"To-many relation '%s' can only contain record states.",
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

	public function isExplicitlyEdited(): bool
	{
		return $this->explicitlyEdited;
	}

	public function markExplicitlyEdited(): void
	{
		$this->explicitlyEdited = true;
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

	public function addPendingRecord(RecordState $item): void
	{
		$id = $this->memberKey($item);
		$this->add($item);
		if (array_key_exists($id, $this->added)) {
			$this->recordBackedPendingAdds[$id] = true;
		}
	}

	public function remove(RecordState $item): void
	{
		$id = $this->memberKey($item);
		$isKnown = array_key_exists($id, $this->knownItems);

		if ($isKnown) {
			unset($this->knownItems[$id], $this->recordBackedPendingAdds[$id]);
		}

		if (array_key_exists($id, $this->added)) {
			unset($this->added[$id], $this->unkeyedRecords[$id], $this->recordBackedPendingAdds[$id]);

			return;
		}

		if (array_key_exists($id, $this->removed)) {
			return;
		}

		if (! $isKnown && $this->requiresKnownMembershipForRemove()) {
			throw new StateException(sprintf(
				"Cannot remove unknown member from has-many relation '%s' on collection '%s'; membership on this owner must be loaded or verified first.",
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}

		$this->removed[$id] = $item;
		$this->rememberUnkeyedRecord($item, $id);
	}

	public function contains(RecordState $item): bool
	{
		return array_key_exists($this->memberKey($item), $this->knownItems);
	}

	private function requiresKnownMembershipForRemove(): bool
	{
		$collection = $this->owner->getCollection();
		if (! $collection->hasRelation($this->relationName)) {
			return false;
		}

		return $collection->getRelation($this->relationName) instanceof HasManyRelation;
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
	 * Project a tracked record list into this relation state.
	 *
	 * Partial/unloaded: add only. Fully loaded: add missing and remove absent
	 * representation-backed targets (record-backed pending adds are kept).
	 *
	 * @param list<RecordState> $items
	 */
	public function syncFromItems(array $items): void
	{
		if (! $this->isFullyLoaded()) {
			foreach ($items as $item) {
				$this->add($item);
			}

			return;
		}

		$currentIds = [];
		foreach ($items as $item) {
			$currentIds[$this->memberKey($item)] = true;
			$this->add($item);
		}

		foreach ($this->knownItems as $id => $known) {
			// Record-backed pending adds (e.g. flat create) are not represented in the DTO list.
			if (! isset($this->recordBackedPendingAdds[$id]) && ! isset($currentIds[$id])) {
				$this->remove($known);
			}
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
		$this->recordBackedPendingAdds = [];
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
	 * @return list<RecordState>
	 */
	public function getBaselineItems(): array
	{
		return array_values($this->baselineKnownItems);
	}

	/**
	 * @param list<RecordState> $items
	 */
	public function seedBaseline(array $items, bool $full = true): void
	{
		if ($this->hasChanges() || $this->explicitlyEdited) {
			throw new StateException(sprintf(
				"Cannot set baseline on relation '%s' of collection '%s' after edits have already been recorded.",
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}

		$this->knownItems = [];
		$this->unkeyedRecords = [];
		$this->recordBackedPendingAdds = [];

		foreach ($items as $item) {
			if (! $item instanceof RecordState) {
				throw new StateException(sprintf(
					"To-many relation '%s' baseline can only contain record states.",
					$this->relationName,
				));
			}

			$key = $this->memberKey($item);
			$this->knownItems[$key] = $item;
			$this->rememberUnkeyedRecord($item, $key);
		}

		$this->baselineKnownItems = $this->knownItems;
		$this->loadState = $full ? self::LOAD_FULL : self::LOAD_PARTIAL;
	}

	/**
	 * @internal
	 * @return array{
	 *     knownItems: array<string, RecordState>,
	 *     baselineKnownItems: array<string, RecordState>,
	 *     added: array<string, RecordState>,
	 *     removed: array<string, RecordState>,
	 *     loadState: string,
	 *     explicitlyEdited: bool,
	 *     recordBackedPendingAdds: array<string, true>,
	 *     unkeyedRecords: array<string, RecordState>,
	 * }
	 */
	public function createSnapshot(): array
	{
		return [
			'knownItems' => $this->knownItems,
			'baselineKnownItems' => $this->baselineKnownItems,
			'added' => $this->added,
			'removed' => $this->removed,
			'loadState' => $this->loadState,
			'explicitlyEdited' => $this->explicitlyEdited,
			'recordBackedPendingAdds' => $this->recordBackedPendingAdds,
			'unkeyedRecords' => $this->unkeyedRecords,
		];
	}

	/**
	 * @internal
	 * @param array{
	 *     knownItems: array<string, RecordState>,
	 *     baselineKnownItems: array<string, RecordState>,
	 *     added: array<string, RecordState>,
	 *     removed: array<string, RecordState>,
	 *     loadState: string,
	 *     explicitlyEdited: bool,
	 *     recordBackedPendingAdds: array<string, true>,
	 *     unkeyedRecords: array<string, RecordState>,
	 * } $snapshot
	 */
	public function restoreSnapshot(array $snapshot): void
	{
		$this->knownItems = $snapshot['knownItems'];
		$this->baselineKnownItems = $snapshot['baselineKnownItems'];
		$this->added = $snapshot['added'];
		$this->removed = $snapshot['removed'];
		$this->loadState = $snapshot['loadState'];
		$this->explicitlyEdited = $snapshot['explicitlyEdited'];
		$this->recordBackedPendingAdds = $snapshot['recordBackedPendingAdds'];
		$this->unkeyedRecords = $snapshot['unkeyedRecords'];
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
