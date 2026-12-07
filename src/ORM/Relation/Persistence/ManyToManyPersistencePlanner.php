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
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;

final class ManyToManyPersistencePlanner implements RelationPersistencePlannerInterface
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
		}
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		$collection = $this->requireManyToManyChange($relation, $change);
		/** @var M2MRelation $relation */

		$throughCollection = $relation->getThrough()->getCollection();
		$owner = $collection->getOwner();
		$effects = [];

		foreach ($collection->getAdded() as $target) {
			[$values, $agreements] = $this->buildThroughInsertFields($relation, $owner, $target);
			$effect = RowEffect::insert(RowTarget::unique($throughCollection, $values), $values)
				->after($owner, $target);
			foreach ($agreements as [$field, $value]) {
				$effect = $effect->requireSameValue($field, $value);
			}

			$effects[] = $effect;
		}

		foreach ($collection->getRemoved() as $target) {
			[$tuple, $agreements] = $this->buildThroughDeleteTuple($relation, $owner, $target);
			$effect = RowEffect::delete(
				RowTarget::unique($throughCollection, $tuple),
				expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
			);
			foreach ([$owner, $target] as $endpoint) {
				if (! $endpoint->isNew()) {
					$effect = $effect->before($endpoint);
				}
			}
			foreach ($agreements as [$field, $value]) {
				$effect = $effect->requireSameValue($field, $value);
			}

			$effects[] = $effect;
		}

		yield from $effects;
	}

	/**
	 * @return array{0: array<string, mixed>, 1: list<array{0: string, 1: mixed}>}
	 */
	private function buildThroughInsertFields(
		M2MRelation $relation,
		RecordSnapshot $owner,
		RecordSnapshot $target,
	): array {
		$values = [];
		$agreements = [];
		$assign = static function (string $throughField, mixed $value) use (&$values, &$agreements): void {
			if (array_key_exists($throughField, $values)) {
				$agreements[] = [$throughField, $value];
			} else {
				$values[$throughField] = $value;
			}
		};

		foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $throughField]) {
			$assign($throughField, $owner->getValueRef($ownerField));
		}
		foreach ($relation->getThrough()->getKeyPairing()->getPairs() as ['left' => $throughField, 'right' => $targetField]) {
			$assign($throughField, $target->getValueRef($targetField));
		}

		return [$values, $agreements];
	}

	/**
	 * @return array{0: array<string, mixed>, 1: list<array{0: string, 1: mixed}>}
	 */
	private function buildThroughDeleteTuple(
		M2MRelation $relation,
		RecordSnapshot $owner,
		RecordSnapshot $target,
	): array {
		$values = [];
		$agreements = [];
		$resolve = static function (RecordSnapshot $record, string $field): mixed {
			if (! $record->isNew() && $record->hasOriginalValue($field) && $record->getOriginalValue($field) !== null) {
				return $record->getOriginalValue($field);
			}

			return $record->getValueRef($field);
		};
		$assign = static function (string $throughField, mixed $value) use (&$values, &$agreements): void {
			if (array_key_exists($throughField, $values)) {
				$agreements[] = [$throughField, $value];
			} else {
				$values[$throughField] = $value;
			}
		};

		foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $throughField]) {
			$assign($throughField, $resolve($owner, $ownerField));
		}
		foreach ($relation->getThrough()->getKeyPairing()->getPairs() as ['left' => $throughField, 'right' => $targetField]) {
			$assign($throughField, $resolve($target, $targetField));
		}

		return [$values, $agreements];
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
