<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;

final class ManyToManyPersistencePlanner implements RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		$collection = $this->requireManyToManyCollection($relation, $state);
		$owner = $collection->getOwner();

		foreach ($collection->getAdded() as $added) {
			InverseOwnershipGuard::assertTargetCollection($relation, $added);
		}

		$removed = $collection->getRemoved();
		if ($removed === []) {
			return;
		}

		$baselineKeys = [];
		if ($collection->isFullyLoaded()) {
			foreach ($collection->getBaselineItems() as $baselineItem) {
				$baselineKeys[RelationMemberIdentity::key($baselineItem)] = true;
			}
		}

		foreach ($removed as $item) {
			InverseOwnershipGuard::assertTargetCollection($relation, $item);

			if ($collection->isFullyLoaded() && ! isset($baselineKeys[RelationMemberIdentity::key($item)])) {
				throw new StateException(sprintf(
					"Cannot detach unknown target from fully loaded relation '%s' on collection '%s'.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}
		}
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$collection = $this->requireManyToManyCollection($relation, $change);
		/** @var M2MRelation $relation */

		$through = $relation->getThrough();
		$throughCollection = $through->getCollection();
		$generated = $through->usesGeneratedCollection();
		$owner = $collection->getOwner();

		foreach ($collection->getAdded() as $target) {
			$context->assertManagedRecord($target, $relation, 'target');
			[$ownerValues, $targetValues] = $this->buildThroughValues($relation, $owner, $target);
			$values = array_replace($ownerValues, $targetValues);
			if ($generated) {
				$this->assertSharedValuesMatch($relation, $ownerValues, $targetValues);
				$link = RecordState::new($throughCollection, $values);
				$context->getRecords()->add($link);
				$context->requireRecordOrder($owner, $link);
				$context->requireRecordOrder($target, $link);
			} else {
				$context->getCommands()->add(new InsertCommand($throughCollection, $values));
			}
		}

		foreach ($collection->getRemoved() as $target) {
			$context->assertManagedRecord($target, $relation, 'target');
			[$ownerValues, $targetValues] = $this->buildThroughValues($relation, $owner, $target);
			if ($generated) {
				$this->removeGeneratedLink($context, $relation, $throughCollection, $ownerValues, $targetValues, $owner, $target);
			} else {
				$context->getCommands()->add(new DeleteCommand(
					$throughCollection,
					array_replace($ownerValues, $targetValues),
					ExpectedAffectedRows::zeroOrOne(),
				));
			}
		}
	}

	public function onCommand(
		CommandInterface $command,
		RecordState $record,
		RelationInterface $relation,
		RelationStateInterface $change,
	): void {
	}

	/**
	 * @param array<string, ValueRef> $ownerValues
	 * @param array<string, ValueRef> $targetValues
	 */
	private function removeGeneratedLink(
		PersistenceContext $context,
		M2MRelation $relation,
		CollectionInterface $through,
		array $ownerValues,
		array $targetValues,
		RecordState $owner,
		RecordState $target,
	): void {
		[$ownerIdentity, $ownerUsesBaseline] = $this->unlinkIdentity($owner, $ownerValues);
		[$targetIdentity, $targetUsesBaseline] = $this->unlinkIdentity($target, $targetValues);
		$this->assertSharedValuesMatch($relation, $ownerIdentity, $targetIdentity);
		$key = $through->getKeyFromRecord(array_replace($ownerIdentity, $targetIdentity), allowColumnNames: false);
		$records = $context->getRecords();
		$link = $records->get($key) ?? $records->bindClean($key, $key->getValues());
		if (! $link->isRemoved()) {
			$link->markRemoved();
			$context->expectDeleteRows($link, ExpectedAffectedRows::zeroOrOne());
		}

		foreach ([[$owner, $ownerUsesBaseline], [$target, $targetUsesBaseline]] as [$endpoint, $usesBaseline]) {
			if ($usesBaseline) {
				$context->requireRecordOrder($link, $endpoint);
			} else {
				$context->requireRecordOrder($endpoint, $link);
			}
		}
	}

	/**
	 * @param array<string, ValueRef> $values
	 * @return array{array<string, mixed>, bool}
	 */
	private function unlinkIdentity(RecordState $endpoint, array $values): array
	{
		$baseline = $endpoint->getOriginalValues();
		$identity = [];
		foreach ($values as $field => $value) {
			$original = $baseline[$value->getField()] ?? null;
			if ($original === null || $original instanceof ValueRef) {
				return [array_map(static fn (ValueRef $value): mixed => $value->resolve(), $values), false];
			}

			$identity[$field] = $original;
		}

		return [$identity, true];
	}

	/**
	 * @param array<string, mixed> $ownerValues
	 * @param array<string, mixed> $targetValues
	 */
	private function assertSharedValuesMatch(M2MRelation $relation, array $ownerValues, array $targetValues): void
	{
		foreach (array_intersect_key($ownerValues, $targetValues) as $field => $ownerValue) {
			$targetValue = $targetValues[$field];
			if ($ownerValue instanceof ValueRef && $targetValue instanceof ValueRef && $ownerValue->equals($targetValue)) {
				continue;
			}
			if ($ownerValue instanceof ValueRef && $ownerValue->isResolved()) {
				$ownerValue = $ownerValue->resolve();
			}
			if ($targetValue instanceof ValueRef && $targetValue->isResolved()) {
				$targetValue = $targetValue->resolve();
			}
			if ($ownerValue !== $targetValue) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' requires matching endpoint values for shared through field '%s'.",
					$relation->getName(),
					$field,
				));
			}
		}
	}

	/**
	 * @return array{array<string, ValueRef>, array<string, ValueRef>}
	 */
	private function buildThroughValues(M2MRelation $relation, RecordState $owner, RecordState $target): array
	{
		$ownerValues = [];
		foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $throughField]) {
			$ownerValues[$throughField] = $owner->getValueRef($ownerField);
		}
		$targetValues = [];
		foreach ($relation->getThrough()->getKeyPairing()->getPairs() as ['left' => $throughField, 'right' => $targetField]) {
			$targetValues[$throughField] = $target->getValueRef($targetField);
		}

		return [$ownerValues, $targetValues];
	}

	private function requireManyToManyCollection(RelationInterface $relation, RelationStateInterface $change): ToManyRelationState
	{
		if (! $change instanceof ToManyRelationState) {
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
