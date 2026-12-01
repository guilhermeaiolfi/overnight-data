<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationRelationSchema;

final class RelationRepresentationSynchronizer
{
	public function __construct(private readonly ?ConversionGateway $gateway = null)
	{
	}

	/**
	 * @param iterable<object, RepresentationState> $reps
	 * @return list<RelationStateInterface>
	 */
	public function sync(
		iterable $reps,
		RelationStateStore $relations,
		?RepresentationStateStore $states = null,
		?RepresentationReader $operation = null,
	): array {
		$touched = [];
		$touchedIds = [];
		$reader = $operation?->forGateway($this->gateway) ?? new RepresentationReader($this->gateway);
		if ($states === null) {
			if (! $reps instanceof RepresentationStateStore) {
				throw new SyncException('A tracked representation store is required when synchronizing a subset.');
			}
			$states = $reps;
		}

		foreach ($reps as $representation => $state) {
			$objectReader = $reader->withObject($representation);
			foreach ($state->getSchema()->getRelations() as $relationSchema) {
				$owner = $state->requireRootRecord();
				if ($relationSchema->isMany()) {
					$this->syncMany($objectReader, $relationSchema, $owner, $state, $relations, $states, $touched, $touchedIds);

					continue;
				}

				if ($relationSchema->isSingle()) {
					$this->syncOne($objectReader, $relationSchema, $owner, $state, $relations, $states, $touched, $touchedIds);
				}
			}
		}

		return $touched;
	}

	public function snapshotRelationBaselines(
		RepresentationStateStore $states,
		RecordState $owner,
		string $relationName,
	): void {
		$reader = new RepresentationReader($this->gateway);
		foreach ($states as $representation => $state) {
			if ($state->getRootRecord() !== $owner) {
				continue;
			}

			$objectReader = $reader->withObject($representation);
			foreach ($state->getSchema()->getRelations() as $relationSchema) {
				if ($relationSchema->getRelationName() !== $relationName) {
					continue;
				}

				$path = $relationSchema->getPath();
				if ($state->hasBaseline($path)) {
					continue;
				}

				try {
					if ($relationSchema->isMany()) {
						$result = $objectReader->readItems($relationSchema, $this->syncError(...));
						if ($result->isMissing()) {
							continue;
						}

						$records = [];
						foreach ($result->getValue() as $item) {
							$records[] = $this->resolveRelatedRecord($states, $item, $path);
						}
						$state->acceptSyncedValues([$path => $records]);

						continue;
					}

					$result = $objectReader->readTarget($relationSchema, $this->syncError(...));
					if ($result->isMissing()) {
						continue;
					}

					$target = $result->getValue();
					$record = $target === null ? null : $this->resolveRelatedRecord($states, $target, $path);
					$state->acceptSyncedValues([$path => $record]);
				} catch (SyncException) {
					continue;
				}
			}
		}
	}

	/**
	 * @param list<RelationStateInterface> $touched
	 * @param array<int, true> $touchedIds
	 */
	private function syncMany(
		ObjectRepresentationReader $reader,
		RepresentationRelationSchema $relationSchema,
		RecordState $owner,
		RepresentationState $state,
		RelationStateStore $relations,
		RepresentationStateStore $states,
		array &$touched,
		array &$touchedIds,
	): void {
		$relationName = $relationSchema->getRelationName();
		$path = $relationSchema->getPath();

		$result = $reader->readItems($relationSchema, $this->syncError(...));
		if ($result->isMissing() && $relationSchema->shouldSkipWhenMissing()) {
			return;
		}
		$records = [];
		foreach ($result->getValue() as $item) {
			$records[] = $this->resolveRelatedRecord($states, $item, $path);
		}

		$existing = $relations->get($owner, $relationName);
		if ($existing instanceof ToManyRelationState && $existing->isExplicitlyEdited()) {
			if ($state->hasBaseline($path)) {
				$baseline = $state->getBaseline($path);
				if (is_array($baseline) && $this->sameRecordSet($baseline, $records)) {
					return;
				}
			}

			if ($existing->isFullyLoaded() && $this->sameRecordSet($records, $existing->getItems())) {
				$state->acceptSyncedValues([$path => $records]);

				return;
			}

			throw new SyncException(sprintf(
				"Cannot synchronize relation '%s' on path '%s' because the representation was modified after an explicit relation edit.",
				$relationName,
				$path,
			));
		}

		$relation = $relations->getOrCreate(
			$owner,
			$relationName,
			RelationCardinality::MANY,
			$relationSchema->getRelatedSchema(),
		);
		$this->applyLoadKnowledge($relation, $relationSchema);
		$relation->syncFromItems($records);
		$state->acceptSyncedValues([$path => $records]);
		$this->touch($relation, $touched, $touchedIds);
	}

	private function applyLoadKnowledge(
		ToManyRelationState $relation,
		RepresentationRelationSchema $relationSchema,
	): void {
		match ($relationSchema->getLoadKnowledge()) {
			RelationLoadKnowledge::Full => $relation->markFullyLoaded(),
			RelationLoadKnowledge::Partial => $relation->markPartiallyLoaded(),
			RelationLoadKnowledge::Unknown => null,
		};
	}

	/**
	 * @param list<RelationStateInterface> $touched
	 * @param array<int, true> $touchedIds
	 */
	private function syncOne(
		ObjectRepresentationReader $reader,
		RepresentationRelationSchema $relationSchema,
		RecordState $owner,
		RepresentationState $state,
		RelationStateStore $relations,
		RepresentationStateStore $states,
		array &$touched,
		array &$touchedIds,
	): void {
		$relationName = $relationSchema->getRelationName();
		$path = $relationSchema->getPath();

		$result = $reader->readTarget($relationSchema, $this->syncError(...));
		if ($result->isMissing() && $relationSchema->shouldSkipWhenMissing()) {
			return;
		}
		$target = $result->getValue();
		$record = $target === null ? null : $this->resolveRelatedRecord($states, $target, $path);

		$existing = $relations->get($owner, $relationName);
		if ($existing instanceof ToOneRelationState && $existing->isExplicitlyEdited()) {
			if ($state->hasBaseline($path)) {
				$baseline = $state->getBaseline($path);
				if (($baseline === null || $baseline instanceof RecordState) && RelationMemberIdentity::same($baseline, $record)) {
					return;
				}
			}

			if (RelationMemberIdentity::same($record, $existing->getTarget())) {
				$state->acceptSyncedValues([$path => $record]);

				return;
			}

			throw new SyncException(sprintf(
				"Cannot synchronize relation '%s' on path '%s' because the representation was modified after an explicit relation edit.",
				$relationName,
				$path,
			));
		}

		$relation = $relations->getOrCreate(
			$owner,
			$relationName,
			RelationCardinality::SINGLE,
			$relationSchema->getRelatedSchema(),
		);
		if (! ($relation->isBaselineKnown() && RelationMemberIdentity::same($relation->getTarget(), $record))) {
			$relation->set($record);
		}
		$state->acceptSyncedValues([$path => $record]);
		$this->touch($relation, $touched, $touchedIds);
	}

	private function resolveRelatedRecord(
		RepresentationStateStore $states,
		object $object,
		string $path,
	): RecordState {
		$tracked = $this->requireTrackedRepresentation($states, $object, $path);
		$record = $tracked->getRootRecord() ?? $tracked->getSingleRecord();
		if ($record instanceof RecordState) {
			return $record;
		}

		throw new SyncException(sprintf(
			"Representation relation path '%s' references a tracked object that cannot be resolved to a record state.",
			$path
		));
	}

	/**
	 * @param array<mixed> $left
	 * @param list<RecordState> $right
	 */
	private function sameRecordSet(array $left, array $right): bool
	{
		$leftKeys = [];
		foreach ($left as $item) {
			if (! $item instanceof RecordState) {
				return false;
			}
			$leftKeys[RelationMemberIdentity::key($item)] = true;
		}

		$rightKeys = [];
		foreach ($right as $item) {
			$rightKeys[RelationMemberIdentity::key($item)] = true;
		}

		return count($leftKeys) === count($rightKeys) && array_diff_key($leftKeys, $rightKeys) === [];
	}

	private function requireTrackedRepresentation(
		RepresentationStateStore $states,
		object $object,
		string $path,
	): RepresentationState {
		$tracked = $states->get($object);
		if ($tracked instanceof RepresentationState) {
			return $tracked;
		}

		throw new SyncException(sprintf(
			"Representation relation path '%s' references an object that is not tracked; adopt or track the related object before synchronization.",
			$path
		));
	}

	/**
	 * @param non-empty-string $message
	 */
	private function syncError(string $message): SyncException
	{
		return new SyncException($message);
	}

	/**
	 * @param list<RelationStateInterface> $touched
	 * @param array<int, true> $touchedIds
	 */
	private function touch(RelationStateInterface $change, array &$touched, array &$touchedIds): void
	{
		$id = spl_object_id($change);
		if (! array_key_exists($id, $touchedIds)) {
			$touchedIds[$id] = true;
			$touched[] = $change;
		}
	}
}
