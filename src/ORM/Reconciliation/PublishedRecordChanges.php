<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\Record\Record;

/**
 * Changes confirmed by one attempt and published before DTO reconciliation.
 *
 * @internal
 */
final readonly class PublishedRecordChanges
{
	/**
	 * @param array<int, array<string, true>> $fields Physical columns by record object ID.
	 * @param array<int, array<string, array<int, true>>> $unlinks Target object IDs by owner object ID and relation name.
	 * @param array<int, Record> $aliases Canonical records by provisional object ID.
	 */
	public function __construct(public array $fields, public array $unlinks, public array $aliases = [])
	{
	}
}
