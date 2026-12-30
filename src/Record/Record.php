<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ArgumentCountError;
use function func_num_args;
use InvalidArgumentException;
use function is_int;
use function is_string;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use OutOfBoundsException;

/**
 * Stable identity with replaceable canonical logical fields.
 * Holds only this database row's own columns; occurrence-specific projections live on RecordRepresentation.
 *
 * Boundary: no Attempt may mutate a Record before confirmed COMMIT;
 * provisional results live on the attempt until post-commit publication.
 */
final class Record
{
	private SharedState $state;

	/**
	 * @param array<string, mixed> $initialFields
	 */
	public function __construct(
		public readonly CollectionInterface $collection,
		?Key $key = null,
		array $initialFields = [],
	) {
		$this->state = SharedState::empty();
		if ($key !== null) {
			$this->confirmKey($key);
		}
		if ($initialFields !== []) {
			$this->confirmValues($initialFields);
		}
	}

	public function getKey(): ?Key
	{
		return $this->state->key;
	}

	public function hasKey(): bool
	{
		return $this->state->key !== null;
	}

	/** Produce a ValueRef for a field on this record (single-column PK produces ValueRef::keyOf). */
	public function ref(string $field): ValueRef
	{
		if ($this->collection->hasPrimaryKey() && $this->collection->getPrimaryKey() === [$field]) {
			return ValueRef::keyOf($this);
		}

		return ValueRef::fieldOf($this, $field);
	}

	public function has(string $field): bool
	{
		if (func_num_args() > 1) {
			throw new ArgumentCountError('Record::has() expects 1 argument; read contextual values from RecordRepresentation instead.');
		}

		return $this->state->has($field);
	}

	public function get(string $field): mixed
	{
		if (func_num_args() > 1) {
			throw new ArgumentCountError('Record::get() expects 1 argument; read contextual values from RecordRepresentation instead.');
		}
		if (! $this->state->has($field)) {
			throw new OutOfBoundsException("Field '{$this->collection->getName()}.{$field}' is not loaded on Record.");
		}

		return $this->state->get($field);
	}

	/** @return array<string, mixed> */
	public function getFields(): array
	{
		return $this->state->getFields();
	}

	/** @internal */
	public function getSharedState(): SharedState
	{
		return $this->state;
	}

	/** @internal Absence on reload invalidates the previous FK without asserting it became null. */
	public function forgetFields(array $fields): void
	{
		$this->state = $this->state->withoutFields($this->collection, $fields);
	}

	/**
	 * Returns an ordered list of scalar values for $fields if all fields are present and non-null.
	 *
	 * @param list<string> $fields
	 * @return list<int|string>|null
	 */
	public function getScalarTuple(array $fields): ?array
	{
		return $this->state->getScalarTuple($fields);
	}

	public function isDeleted(): bool
	{
		return $this->state->deleted;
	}

	/** @internal Session identities use the same scalar domain as the unique indexes. */
	public static function assertSupportedKey(Key $key): void
	{
		foreach ($key->getValues() as $field => $value) {
			if (! is_int($value) && ! is_string($value)) {
				throw new InvalidArgumentException("Identity field '{$field}' must be an integer or string.");
			}
		}
	}

	/**
	 * Attach the confirmed post-commit Key (Reconciliation).
	 * Never replaces an already confirmed Key with a different one.
	 */
	public function confirmKey(Key $key): void
	{
		if ($key->getCollection() !== $this->collection) {
			throw new InvalidArgumentException('Record key belongs to another collection.');
		}
		$this->state = $this->state->withKey($key);
	}

	/** @param array<string, mixed> $values */
	public function confirmValues(array $values): void
	{
		$this->installState($this->prepareValues($values));
	}

	/**
	 * Validate primary identity and prepare the next immutable SharedState from logical values.
	 *
	 * @internal
	 * @param array<string, mixed> $values
	 */
	public function prepareValues(array $values): SharedState
	{
		return $this->state->withValues($this->collection, $values);
	}

	/**
	 * Install a validated or previously captured immutable SharedState on this canonical Record.
	 *
	 * @internal
	 */
	public function installState(SharedState $state): void
	{
		$this->state = $state;
	}

	/** @internal */
	public function markDeleted(): void
	{
		$this->state = $this->state->asDeleted();
	}
}
