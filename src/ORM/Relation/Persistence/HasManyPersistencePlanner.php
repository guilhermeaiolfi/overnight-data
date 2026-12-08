<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;

final class HasManyPersistencePlanner extends AbstractInverseForeignKeyPlanner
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

		$isFullyLoaded = $state->isFullyLoaded();
		foreach ($removed as $item) {
			InverseOwnershipGuard::assertTargetCollection($relation, $item);

			if ($isFullyLoaded && ! $state->hasBaselineItem($item)) {
				throw new StateException(sprintf(
					"Cannot detach unknown target from fully loaded relation '%s' on collection '%s'.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			$this->assertNoOwnershipConflict($relation, $owner, $item);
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
			$effects[] = $this->planLink($relation, $owner, $child);
		}

		foreach ($collection->getRemoved() as $child) {
			$effects[] = $this->planUnlink($relation, $owner, $child);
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
