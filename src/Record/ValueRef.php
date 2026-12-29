<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_key_exists;
use RuntimeException;

/** Symbolic reference to a value not yet materialized (e.g. a PK generated during Execution). */
final readonly class ValueRef
{
	private function __construct(
		public string $kind,
		public Record $record,
		public ?string $field = null,
	) {
	}

	public static function keyOf(Record $record): self
	{
		return new self('key_of', $record);
	}

	public static function fieldOf(Record $record, string $field): self
	{
		return new self('field_of', $record, $field);
	}

	public function getFieldName(): string
	{
		if ($this->field !== null) {
			return $this->field;
		}
		$collection = $this->record->collection;
		if (! $collection->hasPrimaryKey()) {
			throw new RuntimeException("Collection '{$this->record->collection->getName()}' has no primary key for ValueRef::keyOf().");
		}

		return $collection->getPrimaryKey()[0];
	}

	public function equals(self $other): bool
	{
		return $this->record === $other->record && $this->getFieldName() === $other->getFieldName();
	}

	/** @param array<string, mixed> $workingFields */
	public function resolve(array $workingFields, bool &$found = false): mixed
	{
		$field = $this->getFieldName();

		if (array_key_exists($field, $workingFields)) {
			$found = true;

			return $workingFields[$field];
		}
		$found = $this->record->has($field);

		return $found ? $this->record->get($field) : null;
	}
}
