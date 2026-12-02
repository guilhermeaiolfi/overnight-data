<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationState;

final class BelongsToPersistencePlanner implements RelationPersistencePlannerInterface
{
	private TrackedRecordResolver $records;

	public function __construct(?TrackedRecordResolver $records = null)
	{
		$this->records = $records ?? new TrackedRecordResolver();
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		$reference = $this->requireBelongsToReference($relation, $state);
		$target = $reference->getTarget();
		if ($target !== null) {
			InverseOwnershipGuard::assertTargetCollection($relation, $target);
		}
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$reference = $this->requireBelongsToReference($relation, $change);
		/** @var BelongsToRelation $relation */

		$owner = $reference->getOwner();
		$target = $reference->getTarget();
		if ($target !== null) {
			$targetRecord = $this->records->resolve($context, $relation, $target, 'target');
			$foreignKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $targetField]) {
				$foreignKeys[$ownerField] = $targetRecord->getValueRef($targetField);
			}
			$owner->setValues($foreignKeys);

			return;
		}

		if (! $relation->isNullable()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' cannot clear target by nulling inner keys because the relation is not nullable.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		foreach ($relation->getInnerKeys() as $field) {
			$owner->setValue((string) $field, null);
		}
	}

	public function onCommand(
		CommandInterface $command,
		RecordState $record,
		RelationInterface $relation,
		RelationStateInterface $change,
	): void {
	}

	private function requireBelongsToReference(RelationInterface $relation, RelationStateInterface $change): ToOneRelationState
	{
		if (! $change instanceof ToOneRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related reference to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof BelongsToRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a belongs-to relation to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		return $change;
	}
}
