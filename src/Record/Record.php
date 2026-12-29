<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_key_exists;
use function array_replace;
use InvalidArgumentException;
use function is_int;
use function is_string;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use OutOfBoundsException;
use WeakMap;

/**
 * Stable identity with replaceable shared values and weakly owned context bindings.
 * Canonical fields alone participate in keys, indexes and persistence.
 *
 * Limite: nenhuma tentativa (Attempt) pode mutar Record antes do COMMIT confirmado;
 * resultados provisórios vivem na tentativa até a publicação pós-commit.
 */
final class Record
{
	/** @var WeakMap<object, RecordContextInterface>|null */
	private ?WeakMap $contexts = null;

	/** @internal */
	public function context(object $owner): ?RecordContextInterface
	{
		return $this->contexts[$owner] ?? null;
	}

	/** @internal Use RecordStore::bind() for durable contexts. */
	public function setContext(object $owner, ?RecordContextInterface $entry): void
	{
		if ($entry === null) {
			unset($this->contexts[$owner]);

			return;
		}
		$this->contexts ??= new WeakMap();
		$this->contexts[$owner] = $entry;
	}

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

	public function key(): ?Key
	{
		return $this->state->key;
	}

	public function hasKey(): bool
	{
		return $this->state->key !== null;
	}

	/** @return array<string, int|string>|null */
	public function primaryKeyMap(): ?array
	{
		return $this->state->key?->getValues();
	}

	/** Produz ValueRef para um campo deste registro (PK simples gera ValueRef::keyOf). */
	public function ref(string $field): ValueRef
	{
		if ($this->collection->hasPrimaryKey() && $this->collection->getPrimaryKey() === [$field]) {
			return ValueRef::keyOf($this);
		}

		return ValueRef::fieldOf($this, $field);
	}

	public function has(string $field, ?object $context = null): bool
	{
		if ($context === null) {
			return array_key_exists($field, $this->state->fields);
		}

		return ($this->contexts[$context] ?? null)?->has($field) ?? false;
	}

	public function get(string $field, ?object $context = null): mixed
	{
		if ($context === null) {
			if (! array_key_exists($field, $this->state->fields)) {
				throw new OutOfBoundsException("Field '{$this->collection->getName()}.{$field}' is not loaded on Record.");
			}

			return $this->state->fields[$field];
		}

		$entry = $this->contexts[$context] ?? null;
		if ($entry !== null) {
			return $entry->get($field);
		}

		throw new OutOfBoundsException("Path '{$field}' is not loaded in this context.");
	}

	/** @return array<string, mixed> */
	public function fields(): array
	{
		return $this->state->fields;
	}

	/** @internal */
	public function sharedState(): SharedState
	{
		return $this->state;
	}

	/** @internal A ausência na recarga invalida a FK anterior sem afirmar que ela virou null. */
	public function forgetFields(array $fields): void
	{
		$primary = $this->collection->hasPrimaryKey() ? $this->collection->getPrimaryKey() : [];
		$next = $this->state->fields;
		$changed = false;
		foreach ($fields as $field) {
			if (! in_array($field, $primary, true) && array_key_exists($field, $next)) {
				unset($next[$field]);
				$changed = true;
			}
		}
		if ($changed) {
			$this->state = new SharedState($next, $this->state->key, $this->state->deleted);
		}
	}

	/**
	 * Returns an ordered list of scalar values for $fields if all fields are present and non-null.
	 *
	 * @param list<string> $fields
	 * @return list<int|string>|null
	 */
	public function scalarTuple(array $fields): ?array
	{
		return KeyTuple::extract($fields, $this->state->fields);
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
	 * Vincula a Key confirmada pós-commit (Reconciliation).
	 * Não substitui uma Key já confirmada por outra diferente.
	 */
	public function confirmKey(Key $key): void
	{
		if ($key->getCollection() !== $this->collection) {
			throw new InvalidArgumentException('Record key belongs to another collection.');
		}
		self::assertSupportedKey($key);
		$current = $this->state;
		if ($current->key !== null && ! $current->key->equals($key)) {
			throw new LogicException("Record already has a different confirmed Key on '{$this->collection->getName()}'.");
		}

		$merged = array_replace($current->fields, $key->getValues());
		$this->state = new SharedState($merged, $key, $current->deleted);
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
		$current = $this->state;
		if ($values === []) {
			return $current;
		}
		if ($current->key !== null) {
			foreach ($current->key->getValues() as $field => $expected) {
				if (array_key_exists($field, $values) && $values[$field] !== $expected) {
					throw new LogicException("Record already has a different confirmed Key on '{$this->collection->getName()}'.");
				}
			}
		}

		$currentFields = $current->fields;
		if ($currentFields === []) {
			$merged = $values;
		} else {
			$changed = false;
			foreach ($values as $field => $value) {
				if (! array_key_exists($field, $currentFields) || $currentFields[$field] !== $value) {
					$changed = true;

					break;
				}
			}
			if (! $changed) {
				return $current;
			}
			$merged = array_replace($currentFields, $values);
		}

		$key = $current->key;
		if ($key === null && $this->collection->hasPrimaryKey()) {
			$tuple = KeyTuple::extract($this->collection->getPrimaryKey(), $merged);
			if ($tuple !== null) {
				$key = $this->collection->getKey($tuple);
			}
		}

		return new SharedState($merged, $key, $current->deleted);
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
		if (! $this->state->deleted) {
			$this->state = new SharedState($this->state->fields, $this->state->key, deleted: true);
		}
	}
}
