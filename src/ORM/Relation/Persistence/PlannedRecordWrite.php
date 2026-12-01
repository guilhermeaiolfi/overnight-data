<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\ORM\Record\RecordState;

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
}
