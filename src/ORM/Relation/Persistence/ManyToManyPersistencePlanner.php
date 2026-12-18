<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;

final class ManyToManyPersistencePlanner implements RelationPersistencePlannerInterface, MemberWriteGuard
{
	public function guardMemberWrite(RowEffect $effect, RelationInterface $relation, RecordSnapshot $owner): RowEffect
	{
		if (! $relation instanceof M2MRelation || $owner->getKey() === null) {
			throw new RelationPersistenceException('A member write requires a persisted many-to-many owner.');
		}

		$membership = new SelectQuery($relation->getThrough()->getCollection());
		$membership->select(x()->literal(1));
		$identity = $owner->getKey()->getValues();
		$pairing = $relation->getKeyPairing();
		if (array_diff($pairing->getLeftFields(), array_keys($identity)) === []) {
			foreach ($pairing->getPairs() as $pair) {
				$membership->where($membership->field($pair['right'])->eq($identity[$pair['left']]));
			}
		} else {
			$source = $membership->join($owner->getCollection(), name: 'member_owner');
			foreach ($pairing->getPairs() as $pair) {
				$source->on($membership->field($pair['right'])->eq($source->field($pair['left'])));
			}
			foreach ($identity as $field => $value) {
				$membership->where($source->field($field)->eq($value));
			}
		}
		foreach ($relation->getThrough()->getKeyPairing()->getPairs() as $pair) {
			$membership->where($membership->field($pair['left'])->eq($effect->field($pair['right'])));
		}

		return $effect->where(x()->exists($membership));
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		if (! $state instanceof ToManyRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related collection to use %s.",
				$state->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof M2MRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a many-to-many relation to use %s.",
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
		}
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		$collection = $this->requireManyToManyChange($relation, $change);
		/** @var M2MRelation $relation */

		$through = $relation->getThrough()->getCollection();
		$owner = $collection->getOwner();

		foreach ($collection->getAdded() as $target) {
			$ownerKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $throughField]) {
				$ownerKeys[$throughField] = $owner->getValueRef($ownerField);
			}

			$targetKeys = [];
			foreach ($relation->getThrough()->getKeyPairing()->getPairs() as ['left' => $throughField, 'right' => $targetField]) {
				$targetKeys[$throughField] = $target->getValueRef($targetField);
			}

			yield RowEffect::insert(RowTarget::unique($through, $ownerKeys, $targetKeys))
				->after($owner, $target);
		}

		foreach ($collection->getRemoved() as $target) {
			if ($owner->isNew() || $target->isNew()) {
				continue;
			}

			$ownerKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $throughField]) {
				$ownerKeys[$throughField] = $owner->getOriginalValue($ownerField);
			}

			$targetKeys = [];
			foreach ($relation->getThrough()->getKeyPairing()->getPairs() as ['left' => $throughField, 'right' => $targetField]) {
				$targetKeys[$throughField] = $target->getOriginalValue($targetField);
			}

			yield RowEffect::delete(RowTarget::unique($through, $ownerKeys, $targetKeys))
				->expect(ExpectedAffectedRows::zeroOrOne())
				->before($owner, $target);
		}
	}

	private function requireManyToManyChange(RelationInterface $relation, RelationChange $change): ToManyRelationChange
	{
		if (! $change instanceof ToManyRelationChange) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related collection to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		if (! $relation instanceof M2MRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a many-to-many relation to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		return $change;
	}
}
