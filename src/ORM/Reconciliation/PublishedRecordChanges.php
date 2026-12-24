<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Record\Record;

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
	 */
	public function __construct(public array $fields, public array $unlinks)
	{
	}
}
