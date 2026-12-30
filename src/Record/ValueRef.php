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
		return $this->record->getIdentity() === $other->record->getIdentity() && $this->getFieldName() === $other->getFieldName();
	}

	/** @param array<string, scalar|null|self> $workingFields */
	public function resolve(array $workingFields = [], ?RecordStore $store = null): int|float|string|bool|null|self
	{
		if ($store?->isDeleted($this->record)) {
			return $this;
		}
		if (array_key_exists($this->field, $workingFields)) {
			$value = $workingFields[$this->field];

			return $value instanceof self ? $this : $value;
		}
		$record = $store?->getCurrent($this->record) ?? $this->record;

		return $record->has($this->field) ? $record->get($this->field) : $this;
	}
}
