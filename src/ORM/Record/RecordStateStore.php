<?php

declare(strict_types=1);

namespace ON\Data\ORM\Record;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;

final class RecordStateStore
{
	/** @var array<string, RecordState> */
	private array $statesByHash = [];

	/** @var array<string, RecordState> */
	private array $statesByKeyHash = [];

	public function has(Key $key): bool
	{
		return $this->hasKey($key);
	}

	public function get(Key $key): ?RecordState
	{
		return $this->getByKey($key);
	}

	public function add(RecordState $state): void
	{
		$stateHash = $state->getStateHash();
		if (isset($this->statesByHash[$stateHash])) {
			if ($this->statesByHash[$stateHash] !== $state) {
				throw new StateException(sprintf("Record state store already contains a different state for state hash '%s'.", $stateHash));
			}
		} else {
			$this->statesByHash[$stateHash] = $state;
		}

		if ($state->hasKey()) {
			$this->indexKey($state);
		}
	}

	public function hasStateHash(string $stateHash): bool
	{
		return array_key_exists($stateHash, $this->statesByHash);
	}

	public function getByStateHash(string $stateHash): ?RecordState
	{
		return $this->statesByHash[$stateHash] ?? null;
	}

	public function hasKey(Key $key): bool
	{
		return array_key_exists($key->getHash(), $this->statesByKeyHash);
	}

	public function getByKey(Key $key): ?RecordState
	{
		return $this->statesByKeyHash[$key->getHash()] ?? null;
	}

	/**
	 * Tracked record for $key, or null when absent. Throws when the key is tracked as removed.
	 */
	public function getActive(Key $key, string $removedMessage): ?RecordState
	{
		$record = $this->getByKey($key);
		if (! $record instanceof RecordState) {
			return null;
		}

		if ($record->isRemoved()) {
			throw new StateException($removedMessage);
		}

		return $record;
	}

	/** @param array<string, mixed> $values */
	public function bindClean(Key $key, array $values, ?string $removedMessage = null): RecordState
	{
		$existing = $this->getActive($key, $removedMessage ?? sprintf(
			"Cannot bind clean record for collection '%s' because key '%s' is already tracked as removed.",
			$key->getCollection()->getName(),
			$key->getDebugString(),
		));
		if ($existing instanceof RecordState) {
			$existing->mergeCleanValues($values);

			return $existing;
		}

		$record = RecordState::clean($key, $values);
		$this->add($record);

		return $record;
	}

	/**
	 * Find the managed row by persisted values, or assigned values for a pending insert.
	 *
	 * @param array<string, mixed> $identity
	 */
	public function findMatching(CollectionInterface $collection, array $identity): ?RecordState
	{
		if ($identity === []) {
			return null;
		}

		$identity = array_map($this->resolveMatchValue(...), $identity);
		$key = $this->getMatchKey($collection, $identity);
		if ($key !== null && ($record = $this->getByKey($key)) !== null) {
			return $record;
		}

		foreach ($this->statesByHash as $record) {
			if ($record->getCollection() === $collection && $this->matches($record, $identity)) {
				return $record;
			}
		}

		return null;
	}

	/** @param array<string, mixed> $identity */
	public function bindMatching(CollectionInterface $collection, array $identity): RecordState
	{
		$record = $this->findMatching($collection, $identity);
		if ($record !== null) {
			return $record;
		}

		$key = $this->getMatchKey($collection, array_map($this->resolveMatchValue(...), $identity));
		if ($key !== null) {
			return $this->bindClean($key, $key->getValues());
		}

		$record = RecordState::matching($collection, $identity);
		$this->add($record);

		return $record;
	}

	/** @param array<string, mixed> $identity */
	private function matches(RecordState $record, array $identity): bool
	{
		$values = $record->isPersisted() ? $record->getOriginalValues() : $record->getValues();
		foreach ($identity as $field => $value) {
			if (! array_key_exists($field, $values)) {
				return false;
			}
			$actual = $this->resolveMatchValue($values[$field]);
			$sameValue = $value instanceof ValueRef && $actual instanceof ValueRef
				? $value->equals($actual)
				: ValueRef::valuesMatch($value, $actual);
			if (! $sameValue) {
				return false;
			}
		}

		return true;
	}

	private function resolveMatchValue(mixed $value): mixed
	{
		return $value instanceof ValueRef && $value->isResolved() ? $value->resolve() : $value;
	}

	/** @param array<string, mixed> $identity */
	private function getMatchKey(CollectionInterface $collection, array $identity): ?Key
	{
		$fields = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		if ($fields === [] || count($fields) !== count($identity) || array_diff($fields, array_keys($identity)) !== []
			|| array_filter($identity, 'is_scalar') !== $identity) {
			return null;
		}

		return $collection->getKeyFromRecord($identity, allowColumnNames: false);
	}

	/**
	 * PATCH an existing row: reuse or create a key-only clean record, then set present values.
	 *
	 * @param array<string, mixed> $presentValues
	 */
	public function bindExisting(Key $key, array $presentValues, string $removedMessage): RecordState
	{
		$existing = $this->getActive($key, $removedMessage);
		if ($existing instanceof RecordState) {
			$existing->setValues($presentValues);

			return $existing;
		}

		$record = RecordState::clean($key, $key->getValues());
		$this->add($record);
		$record->setValues($presentValues);

		return $record;
	}

	public function indexKey(RecordState $state): void
	{
		$key = $state->getKey();
		if (! $key instanceof Key) {
			throw new StateException('Cannot index a record state without a key in the record state store.');
		}

		$stateHash = $state->getStateHash();
		if (isset($this->statesByHash[$stateHash]) && $this->statesByHash[$stateHash] !== $state) {
			throw new StateException(sprintf("Record state store already contains a different state for state hash '%s'.", $stateHash));
		}

		$this->statesByHash[$stateHash] = $state;

		$hash = $key->getHash();
		if (isset($this->statesByKeyHash[$hash])) {
			if ($this->statesByKeyHash[$hash] === $state) {
				return;
			}

			throw new StateException(sprintf("Record state store already contains a different state for key '%s'.", $hash));
		}

		$this->statesByKeyHash[$hash] = $state;
	}

	public function remove(Key $key): void
	{
		unset($this->statesByKeyHash[$key->getHash()]);
	}

	public function removeState(RecordState $state): void
	{
		$stateHash = $state->getStateHash();
		if (($this->statesByHash[$stateHash] ?? null) === $state) {
			unset($this->statesByHash[$stateHash]);
		}

		$key = $state->getKey();
		if ($key instanceof Key && ($this->statesByKeyHash[$key->getHash()] ?? null) === $state) {
			unset($this->statesByKeyHash[$key->getHash()]);
		}
	}

	public function clear(): void
	{
		$this->statesByHash = [];
		$this->statesByKeyHash = [];
	}

	/**
	 * @return list<RecordState>
	 */
	public function getAll(): array
	{
		return array_values($this->statesByHash);
	}
}
