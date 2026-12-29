<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_values;
use function count;
use function func_num_args;
use InvalidArgumentException;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use ON\Data\Definition\Collection\CollectionInterface;
use const SORT_STRING;

/**
 * Immutable canonical logical slice (exact equality constraints on one or more int|string fields).
 */
final readonly class RecordSlice
{
	/** @var non-empty-list<string> */
	private array $fields;

	/** @var non-empty-list<int|string> */
	private array $values;

	/** @var non-empty-array<string, int|string> */
	private array $map;

	private string $spec;

	private string $encodedValues;

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function __construct(
		private CollectionInterface $collection,
		array $fields,
		array $values,
	) {
		if ($fields === []) {
			throw new InvalidArgumentException('RecordSlice requires at least one field.');
		}
		if (! array_is_list($fields) || ! array_is_list($values)) {
			throw new InvalidArgumentException('RecordSlice fields and values must be lists.');
		}
		if (count($fields) !== count($values)) {
			throw new InvalidArgumentException('RecordSlice fields and values must have the same length.');
		}

		$map = [];
		foreach ($fields as $i => $field) {
			if (! is_string($field) || $field === '') {
				throw new InvalidArgumentException('RecordSlice field names must be non-empty strings.');
			}
			if (! $collection->hasField($field)) {
				throw new InvalidArgumentException("Unknown field '{$collection->getName()}.{$field}' in RecordSlice.");
			}
			if (array_key_exists($field, $map)) {
				throw new InvalidArgumentException("Duplicate field '{$field}' in RecordSlice.");
			}
			$value = $values[$i];
			if (! is_int($value) && ! is_string($value)) {
				throw new InvalidArgumentException("RecordSlice value for '{$collection->getName()}.{$field}' must be an int or string.");
			}
			$map[$field] = $value;
		}

		ksort($map, SORT_STRING);

		/** @var non-empty-list<string> $sortedFields */
		$sortedFields = array_keys($map);
		/** @var non-empty-list<int|string> $sortedValues */
		$sortedValues = array_values($map);

		$this->map = $map;
		$this->fields = $sortedFields;
		$this->values = $sortedValues;
		$this->spec = KeyTuple::encodeSpec($sortedFields);
		$this->encodedValues = KeyTuple::encode($sortedValues);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public static function fromMap(CollectionInterface $collection, array $values): self
	{
		if ($values === []) {
			throw new InvalidArgumentException('RecordSlice requires at least one field.');
		}
		foreach (array_keys($values) as $field) {
			if (! is_string($field)) {
				throw new InvalidArgumentException('RecordSlice field names must be non-empty strings.');
			}
		}

		/** @var array<string, mixed> $values */
		return new self($collection, array_keys($values), array_values($values));
	}

	/**
	 * Return a new slice extended with additional logical field equalities (rejecting duplicate fields).
	 *
	 * @param string|array<string, mixed> $field
	 */
	public function with(string|array $field, mixed $value = null): self
	{
		if (is_array($field)) {
			if (func_num_args() > 1) {
				throw new InvalidArgumentException('RecordSlice::with() does not accept a value argument when given a field map.');
			}
			if ($field === []) {
				throw new InvalidArgumentException('RecordSlice::with() requires at least one field.');
			}
			foreach (array_keys($field) as $name) {
				if (! is_string($name)) {
					throw new InvalidArgumentException('RecordSlice field names must be non-empty strings.');
				}
			}

			return new self(
				$this->collection,
				[...$this->fields, ...array_keys($field)],
				[...$this->values, ...array_values($field)],
			);
		}

		if (func_num_args() !== 2) {
			throw new InvalidArgumentException('RecordSlice::with() requires exactly a field name and value.');
		}

		return new self($this->collection, [...$this->fields, $field], [...$this->values, $value]);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	/** @return non-empty-list<string> */
	public function getFields(): array
	{
		return $this->fields;
	}

	/** @return non-empty-list<int|string> */
	public function getValues(): array
	{
		return $this->values;
	}

	/** @return non-empty-array<string, int|string> */
	public function getMap(): array
	{
		return $this->map;
	}

	/** @param array<string, mixed> $fields */
	public function matches(array $fields): bool
	{
		foreach ($this->map as $field => $expected) {
			if (! array_key_exists($field, $fields) || $fields[$field] !== $expected) {
				return false;
			}
		}

		return true;
	}

	public function equals(self $other): bool
	{
		return $this->collection === $other->collection
			&& $this->spec === $other->spec
			&& $this->encodedValues === $other->encodedValues;
	}

	/** @internal */
	public function getSpec(): string
	{
		return $this->spec;
	}

	/** @internal */
	public function getEncodedValues(): string
	{
		return $this->encodedValues;
	}
}
