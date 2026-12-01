<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\RelationDiff;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\SessionRelationEffects;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\SessionContext;

/**
 * Computes pre-flush {@see RelationDiff} and {@see SessionRelationEffects} using
 * the configured {@see RelationEffectDescriberInterface} planners without mutating records.
 */
final class RelationEffectsPlanner
{
	private RelationEffectValidator $validator;

	public function __construct(?RelationEffectValidator $validator = null)
	{
		$this->validator = $validator ?? new RelationEffectValidator();
	}

	public function requireDescriber(RelationInterface $relation): RelationEffectDescriberInterface
	{
		try {
			$plannerClass = $relation->getPersistencePlanner();
		} catch (InvalidArgumentException $exception) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' has an invalid persistence planner.",
				$relation->getName(),
			), 0, $exception);
		}

		if ($plannerClass === null) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no configured persistence planner.",
				$relation->getName(),
			));
		}

		$planner = new $plannerClass();
		if (! $planner instanceof RelationEffectDescriberInterface) {
			throw new RelationPersistenceException(sprintf(
				"Relation persistence planner '%s' must implement %s to describe pre-flush effects.",
				$plannerClass,
				RelationEffectDescriberInterface::class,
			));
		}

		return $planner;
	}

	public function inspectSession(SessionContext $context): SessionRelationEffects
	{
		$changed = $context->getRelations()->getChanged();
		if ($changed === []) {
			return new SessionRelationEffects();
		}

		$pairs = [];
		$effectsList = [];
		foreach ($changed as $state) {
			$relation = $this->resolveRelation($state);
			$effects = $this->requireDescriber($relation)->describeEffects($context, $relation, $state);
			$pairs[] = [$state, $effects];
			$effectsList[] = $effects;
		}

		$this->validator->validate($context, $effectsList);

		$diffs = [];
		$created = [];
		$updated = [];
		$deleted = [];
		$throughInserts = [];
		$throughDeletes = [];
		$plannedWrites = [];

		foreach ($pairs as [$state, $effects]) {
			$diff = $this->buildDiff($state, $effects);
			$diffs[] = $diff;

			foreach ($diff->createdTargets as $record) {
				$created[$record->getStateHash()] = $record;
			}
			foreach ($diff->updatedTargets as $record) {
				$updated[$record->getStateHash()] = $record;
			}
			foreach ($diff->deletedTargets as $record) {
				$deleted[$record->getStateHash()] = $record;
			}
			foreach ($diff->throughInserts as $insert) {
				$throughInserts[] = $insert;
			}
			foreach ($diff->throughDeletes as $delete) {
				$throughDeletes[] = $delete;
			}
			foreach ($diff->plannedWrites as $write) {
				$plannedWrites[] = $write;
			}
		}

		return new SessionRelationEffects(
			diffs: $diffs,
			createdRecords: array_values($created),
			updatedRecords: array_values($updated),
			deletedRecords: array_values($deleted),
			throughInserts: $throughInserts,
			throughDeletes: $throughDeletes,
			plannedWrites: $plannedWrites,
		);
	}

	public function inspectRelation(
		SessionContext $context,
		RecordState $owner,
		string $relationName,
	): RelationDiff {
		$state = $context->getRelations()->get($owner, $relationName);
		if ($state === null) {
			return new RelationDiff($owner, $relationName);
		}

		if (! $state->hasChanges()) {
			return $this->buildUnchangedDiff($state);
		}

		$targetEffects = null;
		$effectsList = [];
		foreach ($context->getRelations()->getChanged() as $changedState) {
			$relation = $this->resolveRelation($changedState);
			$effects = $this->requireDescriber($relation)->describeEffects($context, $relation, $changedState);
			$effectsList[] = $effects;
			if ($changedState === $state) {
				$targetEffects = $effects;
			}
		}

		if ($targetEffects === null) {
			$relation = $this->resolveRelation($state);
			$targetEffects = $this->requireDescriber($relation)->describeEffects($context, $relation, $state);
			$effectsList[] = $targetEffects;
		}

		$this->validator->validate($context, $effectsList);

		return $this->buildDiff($state, $targetEffects);
	}

	public function resolveRelation(RelationStateInterface $change): RelationInterface
	{
		$relations = $change->getOwner()->getCollection()->getRelations();
		if (! $relations->has($change->getRelationName())) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no relation definition.",
				$change->getRelationName(),
			));
		}

		try {
			return $relations->get($change->getRelationName());
		} catch (RelationException $exception) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no relation definition.",
				$change->getRelationName(),
			), 0, $exception);
		}
	}

	private function buildDiff(RelationStateInterface $state, RelationPlannedEffects $effects): RelationDiff
	{
		[$added, $removed, $current, $baseline] = $this->membershipLists($state);

		$created = [];
		$updated = [];
		foreach ($effects->recordWrites as $write) {
			$record = $write->record;
			$hash = $record->getStateHash();
			if ($record->isNew()) {
				$created[$hash] = $record;

				continue;
			}

			if (! $record->isRemoved() && $write->changesRecord()) {
				$updated[$hash] = $record;
			}
		}

		$throughInserts = [];
		foreach ($effects->throughInserts as $insert) {
			$throughInserts[] = $this->normalizeValues($insert->getValues());
		}

		$throughDeletes = [];
		foreach ($effects->throughDeletes as $delete) {
			$throughDeletes[] = $this->normalizeValues($delete->getIdentity());
		}

		return new RelationDiff(
			owner: $state->getOwner(),
			relationName: $state->getRelationName(),
			added: $added,
			removed: $removed,
			current: $current,
			baseline: $baseline,
			createdTargets: array_values($created),
			updatedTargets: array_values($updated),
			deletedTargets: $this->uniqueRecords($effects->deletedRecords),
			throughInserts: $throughInserts,
			throughDeletes: $throughDeletes,
			plannedWrites: $effects->recordWrites,
		);
	}

	private function buildUnchangedDiff(RelationStateInterface $state): RelationDiff
	{
		[$added, $removed, $current, $baseline] = $this->membershipLists($state);

		return new RelationDiff(
			owner: $state->getOwner(),
			relationName: $state->getRelationName(),
			added: $added,
			removed: $removed,
			current: $current,
			baseline: $baseline,
		);
	}

	/**
	 * @return array{0: list<RecordState>, 1: list<RecordState>, 2: list<RecordState>, 3: list<RecordState>}
	 */
	private function membershipLists(RelationStateInterface $state): array
	{
		if ($state instanceof ToManyRelationState) {
			return [
				$state->getAdded(),
				$state->getRemoved(),
				$state->getItems(),
				$state->getBaselineItems(),
			];
		}

		$baseline = $state->getBaselineTarget();
		$current = $state->getTarget();
		$unchanged = RelationMemberIdentity::same($baseline, $current);

		return [
			! $unchanged && $current !== null ? [$current] : [],
			! $unchanged && $baseline !== null ? [$baseline] : [],
			$current === null ? [] : [$current],
			$baseline === null ? [] : [$baseline],
		];
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function normalizeValues(array $values): array
	{
		$normalized = [];
		foreach ($values as $field => $value) {
			$normalized[$field] = $value instanceof ValueRef && $value->isResolved()
				? $value->resolve()
				: $value;
		}

		return $normalized;
	}

	/**
	 * @param list<RecordState> $records
	 * @return list<RecordState>
	 */
	private function uniqueRecords(array $records): array
	{
		$unique = [];
		foreach ($records as $record) {
			$unique[$record->getStateHash()] = $record;
		}

		return array_values($unique);
	}
}
