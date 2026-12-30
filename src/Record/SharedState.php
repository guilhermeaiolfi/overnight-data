<?php

declare(strict_types=1);

namespace ON\Data\Record;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Support\Exception\ImmutableValueException;
use ON\Data\Support\ImmutableValue;
use ON\Data\Support\ValueComparison;

/**
 * Immutable snapshot of a Record's shared confirmed state (fields, key and deletion flag).
 *
 * Replacing this reference atomically publishes a validated candidate; reinstalling a
 * retained reference restores the Record in O(1) without closures or array copying.
 *
 * @internal
 */
final readonly class SharedState
{
	/**
	 * @param array<string, mixed> $fields Confirmed logical fields (absent !== null).
	 */
	private function __construct(
		private array $fields = [],
		public ?Key $key = null,
		public bool $deleted = false,
	) {
	}

	public static function empty(): self
	{
		static $empty = null;

		return $empty ??= new self();
	}

	public function has(string $field): bool
	{
		return array_key_exists($field, $this->fields);
	}

	public function get(string $field): mixed
	{
		return $this->fields[$field];
	}

	/** @return array<string, mixed> */
	public function getFields(): array
	{
		return $this->fields;
	}

	public function isEmpty(): bool
	{
		return $this->fields === [];
	}

	/**
	 * @param list<string> $fields
	 * @return list<int|string>|null
	 */
	public function getScalarTuple(array $fields): ?array
	{
		return KeyTuple::extract($fields, $this->fields);
	}

	/** @param array<string, mixed> $values */
	public function withValues(CollectionInterface $collection, array $values): self
	{
		$next = $this->fields;
		$changed = false;
		$identity = $this->key?->getValues() ?? [];
		foreach ($values as $field => $value) {
			try {
				$value = ImmutableValue::isolate($value);
			} catch (ImmutableValueException $error) {
				throw new ImmutableValueException("Cannot isolate field '{$collection->getName()}.{$field}': {$error->getMessage()}", 0, $error);
			}
			if (isset($identity[$field]) && $identity[$field] !== $value) {
				throw new LogicException("Record already has a different confirmed Key on '{$collection->getName()}'.");
			}
			if (! $this->has($field) || ! ValueComparison::equals($this->fields[$field], $value)) {
				$next[$field] = $value;
				$changed = true;
			}
		}
		if (! $changed) {
			return $this;
		}

		$key = $this->key;
		if ($key === null && $collection->hasPrimaryKey()) {
			$tuple = KeyTuple::extract($collection->getPrimaryKey(), $next);
			if ($tuple !== null) {
				$key = $collection->getKey($tuple);
			}
		}

		return new self($next, $key, $this->deleted);
	}

	public function withKey(Key $key): self
	{
		Record::assertSupportedKey($key);
		if ($this->key !== null) {
			if (! $this->key->equals($key)) {
				throw new LogicException("Record already has a different confirmed Key on '{$key->getCollection()->getName()}'.");
			}

			return $this;
		}
		foreach ($key->getValues() as $field => $value) {
			if ($this->has($field) && $this->fields[$field] !== $value) {
				throw new LogicException("Record already has a different '{$field}' than the confirmed Key on '{$key->getCollection()->getName()}'.");
			}
		}

		return new self(array_replace($this->fields, $key->getValues()), $key, $this->deleted);
	}

	/** @param list<string> $fields */
	public function withoutFields(CollectionInterface $collection, array $fields): self
	{
		$primary = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$next = $this->fields;
		$changed = false;
		foreach ($fields as $field) {
			if (array_key_exists($field, $next) && ! in_array($field, $primary, true)) {
				unset($next[$field]);
				$changed = true;
			}
		}

		return $changed ? new self($next, $this->key, $this->deleted) : $this;
	}

	public function asDeleted(): self
	{
		return $this->deleted ? $this : new self($this->fields, $this->key, true);
	}
}
