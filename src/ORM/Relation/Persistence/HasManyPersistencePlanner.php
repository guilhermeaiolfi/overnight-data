<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\ConditionalRowCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;

final class HasManyPersistencePlanner implements RelationPersistencePlannerInterface
{
	private TrackedRecordResolver $records;
	private ForeignKeyWriter $keys;

	/** @var array<int, array<string, true>> */
	private array $guardedUnlinks = [];

	public function __construct(?TrackedRecordResolver $records = null, ?ForeignKeyWriter $keys = null)
	{
		$this->records = $records ?? new TrackedRecordResolver();
		$this->keys = $keys ?? new ForeignKeyWriter();
	}

	public function validateTarget(RelationInterface $relation, RecordState $target): void
	{
		InverseOwnershipGuard::assertTargetCollection($relation, $target);
	}

	public function validateState(RelationInterface $relation, RelationStateInterface $state): void
	{
		$collection = $this->requireHasManyCollection($relation, $state);
		$owner = $collection->getOwner();

		foreach ($collection->getAdded() as $added) {
			if ($added instanceof RecordState) {
				$this->validateTarget($relation, $added);
			}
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
			if ($item instanceof RecordState) {
				$this->validateTarget($relation, $item);
			}

			if ($collection->isFullyLoaded() && ! isset($baselineKeys[RelationMemberIdentity::key($item)])) {
				throw new StateException(sprintf(
					"Cannot detach unknown target from fully loaded relation '%s' on collection '%s'.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			if ($item instanceof RecordState && InverseOwnershipGuard::conflictsWithOwner($relation, $owner, $item)) {
				throw new StateException(sprintf(
					"Relation '%s' on owner collection '%s' cannot remove child because it no longer belongs to this owner.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}
		}
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$collection = $this->requireHasManyCollection($relation, $change);
		/** @var HasManyRelation $relation */

		$changeId = spl_object_id($collection);
		$this->guardedUnlinks[$changeId] = [];
		$owner = $collection->getOwner();

		foreach ($collection->getAdded() as $item) {
			$child = $this->records->resolve($context, $relation, $item, 'child');
			$this->keys->copyOwnerKeys($relation, $owner, $child);
		}

		foreach ($collection->getRemoved() as $item) {
			$child = $this->records->resolve($context, $relation, $item, 'child');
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
			InverseOwnershipGuard::requireOwnerOrder($context, $relation, $owner, $child);
			if ($child->getKey() !== null) {
				$this->guardedUnlinks[$changeId][$child->getStateHash()] = true;
			}

			if ($exclusive) {
				if (! $child->isRemoved()) {
					$child->markRemoved();
				}
			} else {
				$this->keys->nullValues($child, $relation->getOuterKeys());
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
			! isset($this->guardedUnlinks[spl_object_id($change)][$record->getStateHash()])
			|| ! $command instanceof ConditionalRowCommand
		) {
			return;
		}

		InverseOwnershipGuard::guardCommand($command, $relation, $change->getOwner());
	}

	private function requireHasManyCollection(RelationInterface $relation, RelationStateInterface $change): ToManyRelationState
	{
		if (! $change instanceof ToManyRelationState) {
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
