<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\ConditionalRowCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationState;

final class HasOnePersistencePlanner implements RelationPersistencePlannerInterface
{
	private TrackedRecordResolver $records;

	/** @var array<int, string> */
	private array $guardedUnlinks = [];

	public function __construct(?TrackedRecordResolver $records = null)
	{
		$this->records = $records ?? new TrackedRecordResolver();
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		$reference = $this->requireHasOneReference($relation, $state);
		$owner = $reference->getOwner();

		$target = $reference->getTarget();
		if ($target !== null) {
			InverseOwnershipGuard::assertTargetCollection($relation, $target);
		}

		if ($reference->hasChanges() && ! $owner->isNew() && ! $reference->isBaselineKnown()) {
			throw new StateException(sprintf(
				"Relation '%s' on collection '%s' requires a known baseline before changing an existing owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$baselineTarget = $reference->getBaselineTarget();
		if (
			$reference->hasChanges()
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

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$reference = $this->requireHasOneReference($relation, $change);
		/** @var HasOneRelation $relation */

		$changeId = spl_object_id($reference);
		unset($this->guardedUnlinks[$changeId]);
		$owner = $reference->getOwner();
		if (! $reference->isBaselineKnown()) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' on owner collection '%s' requires a known baseline before changing an existing owner.",
				$relation->getName(),
				$owner->getCollection()->getName(),
			));
		}

		$currentTarget = $reference->getTarget();
		$baselineTarget = $reference->getBaselineTarget();
		if (RelationMemberIdentity::same($baselineTarget, $currentTarget)) {
			return;
		}

		$currentRecord = $currentTarget === null
			? null
			: $this->records->resolve($context, $relation, $currentTarget, 'target');
		$baselineRecord = $baselineTarget === null
			? null
			: $this->records->resolve($context, $relation, $baselineTarget, 'target');

		if ($baselineRecord !== null) {
			if (InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $baselineRecord, $context->getInitialValues($baselineRecord))) {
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
			InverseOwnershipGuard::requireOwnerOrder($context, $relation, $owner, $baselineRecord);
			if ($baselineRecord->getKey() !== null) {
				$this->guardedUnlinks[$changeId] = $baselineRecord->getStateHash();
			}

			if ($relation->isExclusive()) {
				if (! $baselineRecord->isRemoved()) {
					$baselineRecord->markRemoved();
				}
			} elseif (! $context->wasRemoved($baselineRecord)) {
				foreach ($relation->getOuterKeys() as $field) {
					$baselineRecord->setValue((string) $field, null);
				}
			}
		}

		if ($currentRecord !== null) {
			$foreignKeys = [];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $targetField]) {
				$foreignKeys[$targetField] = $owner->getValueRef($ownerField);
			}
			$currentRecord->setValues($foreignKeys);
			if ($baselineRecord !== null) {
				$context->requireRecordOrder($baselineRecord, $currentRecord);
			}
		}
	}

	public function onCommand(
		CommandInterface $command,
		RecordState $record,
		RelationInterface $relation,
		RelationStateInterface $change,
	): void {
		if (
			($this->guardedUnlinks[spl_object_id($change)] ?? null) !== $record->getStateHash()
			|| ! $command instanceof ConditionalRowCommand
		) {
			return;
		}

		InverseOwnershipGuard::guardCommand($command, $relation, $change->getOwner());
	}

	private function requireHasOneReference(RelationInterface $relation, RelationStateInterface $change): ToOneRelationState
	{
		if (! $change instanceof ToOneRelationState) {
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
