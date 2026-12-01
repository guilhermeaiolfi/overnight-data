<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

/**
 * Foreign-key or join-column field writes planned for one record.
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
			if ($value instanceof ValueRef) {
				if (! $value->isResolved()) {
					return true;
				}

				$value = $value->resolve();
			}

			if (! $this->record->hasValue($field) || $this->record->getValue($field) !== $value) {
				return true;
			}
		}

		return false;
	}
}
