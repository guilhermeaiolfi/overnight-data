<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\PlannedRecordWrite;

/**
 * Membership and pre-flush write diff produced by {@see RelationEditor} or {@see Session::relationEffects()}.
 */
final readonly class RelationDiff
{
	/**
	 * @param list<RecordState> $added
	 * @param list<RecordState> $removed
	 * @param list<RecordState> $current
	 * @param list<RecordState> $baseline
	 * @param list<RecordState> $createdTargets New targets receiving FK/key writes from this relation
	 * @param list<RecordState> $updatedTargets Existing targets/owners whose fields will be updated on flush
	 * @param list<RecordState> $deletedTargets Existing records marked for deletion on flush
	 * @param list<array<string, mixed>> $throughInserts
	 * @param list<array<string, mixed>> $throughDeletes
	 * @param list<PlannedRecordWrite> $plannedWrites
	 */
	public function __construct(
		public RecordState $owner,
		public string $relationName,
		public array $added = [],
		public array $removed = [],
		public array $current = [],
		public array $baseline = [],
		public array $createdTargets = [],
		public array $updatedTargets = [],
		public array $deletedTargets = [],
		public array $throughInserts = [],
		public array $throughDeletes = [],
		public array $plannedWrites = [],
	) {
	}

	public function hasChanges(): bool
	{
		return $this->added !== []
			|| $this->removed !== []
			|| $this->createdTargets !== []
			|| $this->updatedTargets !== []
			|| $this->deletedTargets !== []
			|| $this->throughInserts !== []
			|| $this->throughDeletes !== []
			|| $this->plannedWrites !== [];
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
}
