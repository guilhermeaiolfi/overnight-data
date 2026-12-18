<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;

final class BelongsToPersistencePlanner implements RelationPersistencePlannerInterface, MemberWriteGuard
{
	public function guardMemberWrite(RowEffect $effect, RelationInterface $relation, RecordSnapshot $owner): RowEffect
	{
		return InverseOwnershipGuard::guardEffect($effect, $relation, $owner);
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		if (! $state instanceof ToOneRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related reference to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof BelongsToRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a belongs-to relation to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		$target = $state->getTarget();
		if ($target !== null) {
			InverseOwnershipGuard::assertTargetCollection($relation, $target);
		}
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		$reference = $this->requireBelongsToChange($relation, $change);
		/** @var BelongsToRelation $relation */

		$owner = $reference->getOwner();
		$target = $reference->getTarget();
		if ($target !== null) {
			$foreignKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $targetField]) {
				$foreignKeys[$ownerField] = $target->getValueRef($targetField);
			}

			yield RowEffect::update($owner, $foreignKeys);

			return;
		}

		if (! $relation->isNullable()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' cannot clear target by nulling inner keys because the relation is not nullable.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$nullKeys = [];
		foreach ($relation->getInnerKeys() as $field) {
			$nullKeys[(string) $field] = null;
		}

		yield RowEffect::update($owner, $nullKeys);
	}

	private function requireBelongsToChange(RelationInterface $relation, RelationChange $change): ToOneRelationChange
	{
		if (! $change instanceof ToOneRelationChange) {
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
