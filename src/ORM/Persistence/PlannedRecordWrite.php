<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

/**
 * Buffered field writes queued against a single record during relation planning.
 */
final readonly class PlannedRecordWrite
{
	/**
	 * @param array<string, mixed> $values
	 */
	public function __construct(
		public RecordState $record,
		public array $values,
	) {
	}

	public function changesRecord(): bool
	{
		foreach ($this->values as $field => $value) {
			if ($value instanceof ValueRef && $value->isResolved()) {
				$value = $value->resolve();
			}

			if (! $this->record->hasValue($field)) {
				return true;
			}

			$current = $this->record->getValue($field);
			if ($value instanceof ValueRef) {
				if ($current instanceof ValueRef && $current->equals($value)) {
					continue;
				}

				return true;
			}

			if ($current instanceof ValueRef && $current->isResolved()) {
				$current = $current->resolve();
			}

			if ($current !== $value) {
				return true;
			}
		}

		return false;
	}
}
