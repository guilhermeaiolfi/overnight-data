<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ArgumentCountError;
use function func_num_args;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use OutOfBoundsException;

/** One immutable observation of a row, in logical fields and canonical storage scalars. */
final readonly class Record
{
	private ?Key $key;

	/** @var array<string, scalar|null> */
	private array $fields;

	/** @param array<string, mixed> $initialFields */
	public function __construct(
		public CollectionInterface $collection,
		?Key $key = null,
		array $initialFields = [],
		private bool $deleted = false,
	) {
		if ($key !== null && $key->getCollection() !== $collection) {
			throw new InvalidArgumentException('Record key belongs to another collection.');
		}
		$fields = $key?->getValues() ?? [];
		foreach ($initialFields as $field => $value) {
			self::assertValue($field, $value);
			if (isset($fields[$field]) && $fields[$field] !== $value) {
				throw new LogicException("Record already has a different confirmed Key on '{$collection->getName()}'.");
			}
			$fields[$field] = $value;
		}
		if ($key === null && $collection->hasPrimaryKey() && KeyTuple::extract($collection->getPrimaryKey(), $fields) !== null) {
			$key = $collection->getKeyFromRecord($fields);
		}
		$this->key = $key;
		$this->fields = $fields;
	}

	public function getKey(): ?Key
	{
		return $this->key;
	}

	public function hasKey(): bool
	{
		return $this->key !== null;
	}

	/** @internal Keyless occurrences and pending inputs can only match themselves. */
	public function getIdentityHash(): string|int
	{
		return $this->key === null ? spl_object_id($this) : spl_object_id($this->collection) . ':' . $this->key->getHash();
	}

	public function sameRow(?self $other): bool
	{
		return $this === $other || ($this->key !== null && $other?->key !== null
			&& $this->collection === $other->collection && $this->key->equals($other->key));
	}

	/** @param iterable<Record> $records */
	public function isIn(iterable $records): bool
	{
		foreach ($records as $record) {
			if ($this->sameRow($record)) {
				return true;
			}
		}

		return false;
	}

	public function ref(string $field): ValueRef
	{
		return ValueRef::fieldOf($this, $field);
	}

	/** @internal Validate the resolved value at every low-level write entry point. */
	public static function assertValue(string $field, mixed $value): void
	{
		if (($value !== null && ! is_scalar($value)) || (is_float($value) && ! is_finite($value))) {
			throw new InvalidArgumentException("Field '{$field}' requires a finite database scalar or null.");
		}
	}

	public function has(string $field): bool
	{
		if (func_num_args() > 1) {
			throw new ArgumentCountError('Record::has() expects 1 argument; read contextual values from RecordRepresentation instead.');
		}

		return array_key_exists($field, $this->fields);
	}

	public function get(string $field): int|float|string|bool|null
	{
		if (func_num_args() > 1) {
			throw new ArgumentCountError('Record::get() expects 1 argument; read contextual values from RecordRepresentation instead.');
		}
		if (! array_key_exists($field, $this->fields)) {
			throw new OutOfBoundsException("Field '{$this->collection->getName()}.{$field}' is not loaded on Record.");
		}

		return $this->fields[$field];
	}

	/** @return array<string, scalar|null> */
	public function getFields(): array
	{
		return $this->fields;
	}

	/**
	 * @param list<string> $fields
	 * @return list<scalar>|null
	 */
	public function getScalarTuple(array $fields): ?array
	{
		return KeyTuple::extract($fields, $this->fields);
	}

	public function isDeleted(): bool
	{
		return $this->deleted;
	}

	/** @param array<string, mixed> $values */
	public function withValues(array $values): self
	{
		foreach ($values as $name => $value) {
			if (! $this->has($name) || $this->fields[$name] !== $value) {
				return new self($this->collection, $this->key, array_replace($this->fields, $values), $this->deleted);
			}
		}

		return $this;
	}

	/** @internal Absence after a full reload does not imply SQL NULL. */
	public function withoutFields(array $fields): self
	{
		$next = $this->fields;
		foreach ($fields as $field) {
			if (! isset($this->key?->getValues()[$field])) {
				unset($next[$field]);
			}
		}

		return new self($this->collection, $this->key, $next, $this->deleted);
	}

	public function asDeleted(): self
	{
		return new self($this->collection, $this->key, $this->fields, true);
	}
}
