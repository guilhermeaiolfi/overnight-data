<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RelationLoadKnowledge;

final readonly class ChangeSet
{
	/** @var array<string, RecordSnapshot> */
	private array $recordsByHash;

	/** @var list<RecordSnapshot> */
	private array $records;

	/** @var list<RelationChange> */
	private array $relationChanges;

	/**
	 * @param list<RecordSnapshot> $records Changed records to plan.
	 * @param list<RelationChange> $relationChanges
	 * @param list<RecordSnapshot> $allRecords All managed record snapshots, including clean records.
	 */
	public function __construct(
		array $records = [],
		array $relationChanges = [],
		array $allRecords = [],
	) {
		$this->records = array_values($records);
		$this->relationChanges = array_values($relationChanges);

		$indexed = [];
		foreach ($allRecords as $record) {
			$indexed[$record->getStateHash()] = $record;
		}
		foreach ($this->records as $record) {
			$indexed[$record->getStateHash()] ??= $record;
		}
		if ($allRecords === []) {
			foreach ($this->relationChanges as $change) {
				$owner = $change->getOwner();
				$indexed[$owner->getStateHash()] ??= $owner;
				if ($change instanceof ToOneRelationChange) {
					foreach ([$change->getBaselineTarget(), $change->getTarget()] as $endpoint) {
						if ($endpoint !== null) {
							$indexed[$endpoint->getStateHash()] ??= $endpoint;
						}
					}
				} elseif ($change instanceof ToManyRelationChange) {
					foreach ([$change->getBaselineItems(), $change->getAdded(), $change->getRemoved()] as $list) {
						foreach ($list as $endpoint) {
							$indexed[$endpoint->getStateHash()] ??= $endpoint;
						}
					}
				}
			}
		}

		$this->recordsByHash = $indexed;
	}

	public static function capture(SessionContext $context): self
	{
		$recordStatesByHash = [];
		$allRecords = [];
		$changedRecords = [];

		foreach ($context->getRecords()->getAll() as $record) {
			$hash = $record->getStateHash();
			$recordStatesByHash[$hash] = $record;
			$snapshot = RecordSnapshot::fromState($record);
			$allRecords[$hash] = $snapshot;

			if (! $record->isClean()) {
				$changedRecords[] = $snapshot;
			}
		}

		$snapshotFor = static function (RecordState $record, string $relationName, string $role) use ($recordStatesByHash, $allRecords): RecordSnapshot {
			$hash = $record->getStateHash();
			if (($recordStatesByHash[$hash] ?? null) !== $record) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' %s RecordState is not managed by the session.",
					$relationName,
					$role,
				));
			}

			return $allRecords[$hash];
		};

		$relationChanges = [];
		foreach ($context->getRelations()->getChanged() as $state) {
			$relationName = $state->getRelationName();
			$owner = $snapshotFor($state->getOwner(), $relationName, 'owner');

			if ($state instanceof ToOneRelationState) {
				$baseline = $state->getBaselineTarget();
				$target = $state->getTarget();
				$relationChanges[] = new ToOneRelationChange(
					$owner,
					$relationName,
					$baseline !== null ? $snapshotFor($baseline, $relationName, 'target') : null,
					$target !== null ? $snapshotFor($target, $relationName, 'target') : null,
					$state->isBaselineKnown() ? RelationLoadKnowledge::Full : RelationLoadKnowledge::Unknown,
				);

				continue;
			}

			if ($state instanceof ToManyRelationState) {
				$map = static fn (array $items): array => array_map(
					static fn (RecordState $item): RecordSnapshot => $snapshotFor($item, $relationName, 'target'),
					$items,
				);
				$knowledge = match (true) {
					$state->isFullyLoaded() => RelationLoadKnowledge::Full,
					$state->isPartiallyLoaded() => RelationLoadKnowledge::Partial,
					default => RelationLoadKnowledge::Unknown,
				};

				$relationChanges[] = new ToManyRelationChange(
					$owner,
					$relationName,
					$map($state->getBaselineItems()),
					$map($state->getAdded()),
					$map($state->getRemoved()),
					$knowledge,
				);

				continue;
			}

			throw new RelationPersistenceException(sprintf(
				"Unsupported relation state '%s' for relation '%s'.",
				$state::class,
				$relationName,
			));
		}

		return new self($changedRecords, $relationChanges, array_values($allRecords));
	}

	/**
	 * @return list<RecordSnapshot>
	 */
	public function getRecords(): array
	{
		return $this->records;
	}

	/**
	 * @return list<RecordSnapshot>
	 */
	public function getAllRecords(): array
	{
		return array_values($this->recordsByHash);
	}

	public function getRecord(string $stateHash): ?RecordSnapshot
	{
		return $this->recordsByHash[$stateHash] ?? null;
	}

	/**
	 * @return list<RelationChange>
	 */
	public function getRelationChanges(): array
	{
		return $this->relationChanges;
	}

	public function isEmpty(): bool
	{
		return $this->records === [] && $this->relationChanges === [];
	}
}
