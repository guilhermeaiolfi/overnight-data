<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;

final class HasOnePersistencePlanner extends AbstractInverseForeignKeyPlanner implements BaselineRequiredPlannerInterface
{
	public function requiresBaselineForExistingOwner(RelationInterface $relation): bool
	{
		return true;
	}

	public function assertBaselineAllowsCreate(
		RelationInterface $relation,
		?RelationStateInterface $state,
	): void {
		if ($state instanceof ToOneRelationState && ($state->getBaselineTarget() !== null || $state->getTarget() !== null)) {
			throw new InvalidArgumentException(sprintf(
				"Relation '%s' already has a related record.",
				$relation->getName(),
			));
		}

		if (! $state instanceof ToOneRelationState || ! $state->isBaselineKnown()) {
			$ownerName = $relation->getParent() instanceof CollectionInterface
				? $relation->getParent()->getName()
				: $relation->getCollectionName();

			throw new StateException(sprintf(
				"Relation '%s' on collection '%s' requires a known baseline before changing an existing owner.",
				$relation->getName(),
				$ownerName,
			));
		}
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
			&& $baselineTarget->getStateHash() !== $target?->getStateHash()
		) {
			$this->assertNoOwnershipConflict($relation, $owner, $baselineTarget);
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
			$effects[] = $this->planUnlink($relation, $owner, $baselineRecord);
		}

		if ($currentRecord !== null) {
			$link = $this->planLink($relation, $owner, $currentRecord);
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
