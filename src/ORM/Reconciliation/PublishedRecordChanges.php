<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\Record\Record;

/**
 * Changes confirmed by one attempt and published before DTO reconciliation.
 *
 * @internal
 */
final readonly class PublishedRecordChanges
{
	/**
	 * @param array<array-key, array<string, true>> $fields Logical fields by row identity.
	 * @param array<array-key, array<string, array<array-key, true>>> $unlinks Target identities by owner identity and relation name.
	 */
	public function __construct(public array $fields, public array $unlinks, private Attempt $attempt)
	{
	}

	public function getRecord(Record $target): Record
	{
		$result = $this->attempt->getResult($target);

		return $this->attempt->recordStore?->getCurrent($result) ?? $result;
	}

	public function affects(CollectionInterface $collection): bool
	{
		foreach ($this->attempt->getOutcomes() as $outcome) {
			if ($outcome->command->getCollection() === $collection) {
				return true;
			}
		}

		return false;
	}
}
