<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_key_exists;

/** Symbolic reference to a value not yet materialized (e.g. a PK generated during Execution). */
final readonly class ValueRef
{
	private function __construct(
		public Record $record,
		private string $field,
	) {
	}

	public static function fieldOf(Record $record, string $field): self
	{
		return new self($record, $field);
	}

	public function getFieldName(): string
	{
		return $this->field;
	}

	public function equals(self $other): bool
	{
		return $this->record->sameRow($other->record) && $this->getFieldName() === $other->getFieldName();
	}

	/** @param array<string, mixed> $workingFields */
	public function resolve(array $workingFields, bool &$found = false, ?RecordStore $store = null): mixed
	{
		$field = $this->getFieldName();

		if (array_key_exists($field, $workingFields)) {
			$found = true;

			return $workingFields[$field];
		}
		$record = $store?->getCurrent($this->record) ?? $this->record;
		$found = ! $record->isDeleted() && $record->has($field);

		return $found ? $record->get($field) : null;
	}
}
