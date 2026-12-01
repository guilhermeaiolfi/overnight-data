<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\SessionContext;

final class HasOnePersistencePlanner implements RelationEffectDescriberInterface
{
	private TrackedRecordResolver $records;
	private ForeignKeyWriter $keys;

	public function __construct(?TrackedRecordResolver $records = null, ?ForeignKeyWriter $keys = null)
	{
		$this->records = $records ?? new TrackedRecordResolver();
		$this->keys = $keys ?? new ForeignKeyWriter();
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$this->describeEffects($context->getSession(), $relation, $change)->applyTo($context);
	}

	public function describeEffects(
		SessionContext $context,
		RelationInterface $relation,
		RelationStateInterface $change,
	): RelationPlannedEffects {
		if (! $change instanceof ToOneRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related reference to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		$reference = $change;
		if (! $relation instanceof HasOneRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a has-one relation to use %s.",
				$reference->getRelationName(),
				self::class,
			));
		}

		$owner = $reference->getOwner();
		if (! $owner->isNew() && ! $reference->isBaselineKnown()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' requires a known baseline before changing an existing owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$currentTarget = $reference->getTarget();
		$baselineTarget = $reference->getBaselineTarget();
		if (RelationMemberIdentity::same($baselineTarget, $currentTarget)) {
			return new RelationPlannedEffects();
		}

		$currentRecord = $currentTarget === null
			? null
			: $this->records->resolveInSession($context, $relation, $currentTarget, 'target');
		$baselineRecord = $baselineTarget === null
			? null
			: $this->records->resolveInSession($context, $relation, $baselineTarget, 'target');

		if ($baselineRecord instanceof RecordState && ! $relation->isExclusive() && ! $relation->isNullable()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' cannot unlink target by nulling outer keys because the relation is not nullable.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$recordWrites = [];
		$deletedRecords = [];
		$recordDependencies = [];

		if ($baselineRecord instanceof RecordState) {
			if ($relation->isExclusive()) {
				$deletedRecords[] = $baselineRecord;
			} else {
				$recordWrites[] = new PlannedRecordWrite($baselineRecord, $this->keys->buildNullValues($relation->getOuterKeys()));
			}
		}

		if ($currentRecord instanceof RecordState) {
			$recordWrites[] = new PlannedRecordWrite($currentRecord, $this->keys->buildOwnerKeyValues($relation, $owner));
			if ($baselineRecord instanceof RecordState) {
				$recordDependencies[] = [$baselineRecord, $currentRecord];
			}
		}

		return new RelationPlannedEffects(
			recordWrites: $recordWrites,
			deletedRecords: $deletedRecords,
			recordDependencies: $recordDependencies,
		);
	}
}
