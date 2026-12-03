<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;

final class ManyToManyPersistencePlanner implements RelationPersistencePlannerInterface
{
	/** @var array<int, array<string, array<string, mixed>>> */
	private array $detachedLinks = [];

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

		$pivot = $relation->getThrough()->getCollection();
		$mapping = new ThroughKeyMapping($relation);
		$owner = $collection->getOwner();
		$records = $context->getRecords();
		$changeId = spl_object_id($change);
		$this->detachedLinks[$changeId] = [];

		foreach ($collection->getAdded() as $target) {
			$context->assertManagedRecord($target, $relation, 'target');
			$values = $mapping->references($owner, $target);
			$link = $records->findMatching($pivot, $values);
			if ($link === null) {
				$link = RecordState::new($pivot, $values, matchBy: array_keys($values));
				$records->add($link);
			} elseif ($link->isRemoved()) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' cannot attach a through record marked for deletion.",
					$relation->getName(),
				));
			} elseif ($link->isPersisted()) {
				$link->setValues($values);
			}
			$context->requireRecordOrder($owner, $link);
			$context->requireRecordOrder($target, $link);
		}

		foreach ($collection->getRemoved() as $target) {
			$context->assertManagedRecord($target, $relation, 'target');
			['values' => $values, 'before' => $before, 'after' => $after] = $mapping->removal($owner, $target);
			$link = $records->bindMatching($pivot, $values);
			if (! $link->isRemoved()) {
				if ($link->isPersisted() && $link->getWriteIdentity() === []) {
					$link->markRemoved($values);
				} else {
					$link->markRemoved();
				}
				$context->expectDeleteRows($link, ExpectedAffectedRows::zeroOrOne());
				$this->detachedLinks[$changeId][$link->getStateHash()] = $values;
			}
			foreach ($before as $record) {
				$context->requireRecordOrder($link, $record);
			}
			foreach ($after as $record) {
				$context->requireRecordOrder($record, $link);
			}
		}
	}

	public function onCommand(
		CommandInterface $command,
		RecordState $record,
		RelationInterface $relation,
		RelationStateInterface $change,
	): void {
		$values = $this->detachedLinks[spl_object_id($change)][$record->getStateHash()] ?? null;
		if (! $command instanceof DeleteCommand || $values === null) {
			return;
		}

		foreach (array_diff_key($values, $command->getIdentity()) as $field => $value) {
			$command->where($command->field($field)->eq($value instanceof ValueRef ? $value->resolve() : $value));
		}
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
