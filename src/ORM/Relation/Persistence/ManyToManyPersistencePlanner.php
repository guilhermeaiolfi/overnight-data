<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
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
			[$values, $agreements] = $this->mergeEndpointValues(
				$this->referencesFrom($owner, $relation->getKeyPairing()),
				$this->referencesFrom($target, $relation->getThrough()->getKeyPairing()->reverse()),
			);
			$effect = RowEffect::insert(RowTarget::unique($throughCollection, $values), $values)
				->after($owner, $target);
			foreach ($agreements as [$field, $value]) {
				$effect = $effect->requireSameValue($field, $value);
			}

			$effects[] = $effect;
		}

		foreach ($collection->getRemoved() as $target) {
			[$tuple, $before, $after, $agreements] = $this->buildThroughRemovalFields($relation, $owner, $target);
			$effect = RowEffect::delete(
				RowTarget::unique($throughCollection, $tuple),
				expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
			);
			if ($before !== []) {
				$effect = $effect->before(...$before);
			}
			if ($after !== []) {
				$effect = $effect->after(...$after);
			}
			foreach ($agreements as [$field, $value]) {
				$effect = $effect->requireSameValue($field, $value);
			}

			$effects[] = $effect;
		}

		yield from $effects;
	}

	/**
	 * @return array{0: array<string, mixed>, 1: list<RecordSnapshot>, 2: list<RecordSnapshot>, 3: list<array{0: string, 1: mixed}>}
	 */
	private function buildThroughRemovalFields(
		M2MRelation $relation,
		RecordSnapshot $owner,
		RecordSnapshot $target,
	): array {
		$ownerPairing = $relation->getKeyPairing();
		$targetPairing = $relation->getThrough()->getKeyPairing()->reverse();

		$before = [];
		$after = [];
		$endpointValues = [];

		foreach ([[$owner, $ownerPairing], [$target, $targetPairing]] as [$record, $pairing]) {
			$baseline = $this->baselineFrom($record, $pairing);
			if ($baseline === null) {
				$after[] = $record;
				$endpointValues[] = $this->referencesFrom($record, $pairing);
			} else {
				$before[] = $record;
				$endpointValues[] = $baseline;
			}
		}

		[$ownerValues, $targetValues] = $endpointValues;
		if ($before !== [] && $after !== [] && array_intersect_key($ownerValues, $targetValues) !== []) {
			$ownerValues = $this->referencesFrom($owner, $ownerPairing);
			$targetValues = $this->referencesFrom($target, $targetPairing);
			$before = [];
			$after = [$owner, $target];
		}

		[$tuple, $agreements] = $this->mergeEndpointValues($ownerValues, $targetValues);

		return [$tuple, $before, $after, $agreements];
	}

	/**
	 * @return array<string, ValueRef>
	 */
	private function referencesFrom(RecordSnapshot $record, RelationKeyPairing $pairing): array
	{
		$values = [];
		foreach ($pairing->getPairs() as ['left' => $source, 'right' => $field]) {
			$values[$field] = $record->getValueRef($source);
		}

		return $values;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function baselineFrom(RecordSnapshot $record, RelationKeyPairing $pairing): ?array
	{
		if ($record->isNew()) {
			return null;
		}

		$values = [];
		foreach ($pairing->getPairs() as ['left' => $source, 'right' => $field]) {
			if (! $record->hasOriginalValue($source)) {
				return null;
			}

			$value = $record->getOriginalValue($source);
			if ($value === null || $value instanceof ValueRef) {
				return null;
			}

			$values[$field] = $value;
		}

		return $values;
	}

	/**
	 * @param array<string, mixed> $ownerValues
	 * @param array<string, mixed> $targetValues
	 * @return array{0: array<string, mixed>, 1: list<array{0: string, 1: mixed}>}
	 */
	private function mergeEndpointValues(array $ownerValues, array $targetValues): array
	{
		$values = $ownerValues;
		$agreements = [];

		foreach ($targetValues as $throughField => $value) {
			if (array_key_exists($throughField, $values)) {
				$agreements[] = [$throughField, $value];
			} else {
				$values[$throughField] = $value;
			}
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
