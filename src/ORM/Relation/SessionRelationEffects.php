<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\PlannedRecordWrite;

/**
 * Aggregated pre-flush relation diffs across an entire {@see Session}.
 */
final readonly class SessionRelationEffects
{
	/**
	 * @param list<RelationDiff> $diffs
	 * @param list<RecordState> $createdRecords
	 * @param list<RecordState> $updatedRecords
	 * @param list<RecordState> $deletedRecords
	 * @param list<array<string, mixed>> $throughInserts
	 * @param list<array<string, mixed>> $throughDeletes
	 * @param list<PlannedRecordWrite> $plannedWrites
	 */
	public function __construct(
		public array $diffs = [],
		public array $createdRecords = [],
		public array $updatedRecords = [],
		public array $deletedRecords = [],
		public array $throughInserts = [],
		public array $throughDeletes = [],
		public array $plannedWrites = [],
	) {
	}

	public function isEmpty(): bool
	{
		return $this->diffs === [];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function plannedValuesFor(RecordState $record): ?array
	{
		$merged = [];
		$matched = false;
		foreach ($this->plannedWrites as $write) {
			if ($write->record === $record) {
				$merged = array_replace($merged, $write->values);
				$matched = true;
			}
		}

		return $matched ? $merged : null;
	}

	public function diffFor(RecordState $owner, string $relationName): ?RelationDiff
	{
		foreach ($this->diffs as $diff) {
			if ($diff->owner === $owner && $diff->relationName === $relationName) {
				return $diff;
			}
		}

		return null;
	}
}
