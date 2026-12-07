<?php

declare(strict_types=1);

namespace ON\Data\ORM\Record;

use ON\Data\ORM\Exception\StateException;

final readonly class ValueRef
{
	private function __construct(
		private RecordSnapshot $record,
		private string $field,
	) {
		if ($field === '') {
			throw new StateException('Value reference field name cannot be empty.');
		}
	}

	public static function field(RecordSnapshot $record, string $field): self
	{
		return new self($record, $field);
	}

	public function getRecord(): RecordSnapshot
	{
		return $this->record;
	}

	public function getField(): string
	{
		return $this->field;
	}

	public function isResolved(): bool
	{
		if (! $this->record->hasValue($this->field)) {
			return false;
		}

		$value = $this->record->getValue($this->field);

		return ! $value instanceof self && $value !== null;
	}

	public function resolve(): mixed
	{
		if (! $this->isResolved()) {
			throw new StateException(sprintf(
				"Value reference '%s.%s' on record '%s' is unresolved.",
				$this->record->getCollection()->getName(),
				$this->field,
				$this->record->getStateHash(),
			));
		}

		return $this->record->getValue($this->field);
	}

	public function equals(self $other): bool
	{
		return $this->record->getStateHash() === $other->record->getStateHash()
			&& $this->field === $other->field;
	}
}
