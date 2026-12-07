<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;

final class HasManyPersistencePlanner implements RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		if (! $state instanceof ToManyRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related collection to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof HasManyRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a has-many relation to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		$owner = $state->getOwner();

		foreach ($state->getAdded() as $added) {
			InverseOwnershipGuard::assertTargetCollection($relation, $added);
		}

		$removed = $state->getRemoved();
		if ($removed === []) {
			return;
		}

		$baselineKeys = [];
		if ($state->isFullyLoaded()) {
			foreach ($state->getBaselineItems() as $baselineItem) {
				$baselineKeys[RelationMemberIdentity::key($baselineItem)] = true;
			}
		}

		foreach ($removed as $item) {
			InverseOwnershipGuard::assertTargetCollection($relation, $item);

			if ($state->isFullyLoaded() && ! isset($baselineKeys[RelationMemberIdentity::key($item)])) {
				throw new StateException(sprintf(
					"Cannot detach unknown target from fully loaded relation '%s' on collection '%s'.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			if (InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $item)) {
				throw new StateException(sprintf(
					"Relation '%s' on owner collection '%s' cannot remove child because it no longer belongs to this owner.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}
		}
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		$collection = $this->requireHasManyChange($relation, $change);
		/** @var HasManyRelation $relation */

		$owner = $collection->getOwner();
		$effects = [];

		foreach ($collection->getAdded() as $child) {
			$foreignKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $childField]) {
				$foreignKeys[$childField] = $owner->getValueRef($ownerField);
			}

			$effects[] = RowEffect::update($child, $foreignKeys);
		}

		foreach ($collection->getRemoved() as $child) {
			if (InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $child)) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' on owner collection '%s' cannot remove child because it no longer belongs to this owner.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			$exclusive = $relation->isExclusive();
			if (! $exclusive && ! $relation->isNullable()) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' on owner collection '%s' cannot remove child by nulling outer keys because the relation is not nullable.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			InverseOwnershipGuard::assertPersistedOwnerForUnlink($relation, $owner, $child);

			if ($exclusive || $child->isRemoved()) {
				$unlink = RowEffect::delete($child);
			} else {
				$nullOuterKeys = [];
				foreach ($relation->getOuterKeys() as $field) {
					$nullOuterKeys[(string) $field] = null;
				}
				$unlink = RowEffect::update($child, $nullOuterKeys);
			}

			$effects[] = InverseOwnershipGuard::guardEffect($unlink, $relation, $owner);
		}

		yield from $effects;
	}

	private function requireHasManyChange(RelationInterface $relation, RelationChange $change): ToManyRelationChange
	{
		if (! $change instanceof ToManyRelationChange) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related collection to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof HasManyRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a has-many relation to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		return $change;
	}
}
