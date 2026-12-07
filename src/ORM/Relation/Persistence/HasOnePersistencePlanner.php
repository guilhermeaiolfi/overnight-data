<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;

final class HasOnePersistencePlanner implements RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		if (! $state instanceof ToOneRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related reference to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof HasOneRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a has-one relation to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		$owner = $state->getOwner();
		$target = $state->getTarget();
		if ($target !== null) {
			InverseOwnershipGuard::assertTargetCollection($relation, $target);
		}

		if ($state->hasChanges() && ! $owner->isNew() && ! $state->isBaselineKnown()) {
			throw new StateException(sprintf(
				"Relation '%s' on collection '%s' requires a known baseline before changing an existing owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$baselineTarget = $state->getBaselineTarget();
		if (
			$state->hasChanges()
			&& $baselineTarget !== null
			&& ! RelationMemberIdentity::same($baselineTarget, $target)
			&& InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $baselineTarget)
		) {
			throw new StateException(sprintf(
				"Relation '%s' on owner collection '%s' cannot unlink target because it no longer belongs to this owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		$reference = $this->requireHasOneChange($relation, $change);
		/** @var HasOneRelation $relation */

		$owner = $reference->getOwner();
		if (! $reference->isBaselineKnown()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' requires a known baseline before changing an existing owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$currentRecord = $reference->getTarget();
		$baselineRecord = $reference->getBaselineTarget();
		if ($this->sameRecord($baselineRecord, $currentRecord)) {
			return;
		}

		$effects = [];
		if ($baselineRecord !== null) {
			if (InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $baselineRecord)) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' on owner collection '%s' cannot unlink target because it no longer belongs to this owner.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			if (! $relation->isExclusive() && ! $relation->isNullable()) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' on owner collection '%s' cannot unlink target by nulling outer keys because the relation is not nullable.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			InverseOwnershipGuard::assertPersistedOwnerForUnlink($relation, $owner, $baselineRecord);

			if ($relation->isExclusive() || $baselineRecord->isRemoved()) {
				$unlink = RowEffect::delete($baselineRecord);
			} else {
				$nullOuterKeys = [];
				foreach ($relation->getOuterKeys() as $field) {
					$nullOuterKeys[(string) $field] = null;
				}
				$unlink = RowEffect::update($baselineRecord, $nullOuterKeys);
			}

			$effects[] = InverseOwnershipGuard::guardEffect($unlink, $relation, $owner);
		}

		if ($currentRecord !== null) {
			$foreignKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $targetField]) {
				$foreignKeys[$targetField] = $owner->getValueRef($ownerField);
			}

			$link = RowEffect::update($currentRecord, $foreignKeys);
			if ($baselineRecord !== null) {
				$link = $link->after($baselineRecord);
			}

			$effects[] = $link;
		}

		yield from $effects;
	}

	private function sameRecord(?RecordSnapshot $left, ?RecordSnapshot $right): bool
	{
		if ($left === null || $right === null) {
			return $left === $right;
		}

		if ($left->getStateHash() === $right->getStateHash()) {
			return true;
		}

		$leftKey = $left->getKey();
		$rightKey = $right->getKey();

		return $leftKey !== null && $rightKey !== null && $leftKey->equals($rightKey);
	}

	private function requireHasOneChange(RelationInterface $relation, RelationChange $change): ToOneRelationChange
	{
		if (! $change instanceof ToOneRelationChange) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related reference to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof HasOneRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a has-one relation to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		return $change;
	}
}
