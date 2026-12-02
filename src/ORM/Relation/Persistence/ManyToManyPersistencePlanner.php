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
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationMemberIdentity;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;

final class ManyToManyPersistencePlanner implements RelationPersistencePlannerInterface
{
	private TrackedRecordResolver $records;
	private ForeignKeyWriter $keys;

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
		$collection = $this->requireManyToManyCollection($relation, $state);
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
		}
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$collection = $this->requireManyToManyCollection($relation, $change);
		/** @var M2MRelation $relation */

		$throughCollection = $relation->getThrough()->getCollection();
		$owner = $collection->getOwner();

		foreach ($collection->getAdded() as $item) {
			$target = $this->records->resolve($context, $relation, $item, 'target');
			$context->getCommands()->add(new InsertCommand(
				$throughCollection,
				$this->buildThroughValues($relation, $owner, $target),
			));
		}

		foreach ($collection->getRemoved() as $item) {
			$target = $this->records->resolve($context, $relation, $item, 'target');
			$context->getCommands()->add(new DeleteCommand(
				$throughCollection,
				$this->buildThroughValues($relation, $owner, $target),
				ExpectedAffectedRows::zeroOrOne(),
			));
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
	 * @return array<string, mixed>
	 */
	private function buildThroughValues(M2MRelation $relation, RecordState $owner, RecordState $target): array
	{
		return array_replace(
			$this->keys->buildValues(
				$relation->getName(),
				$relation->getInnerKeys(),
				$relation->getThrough()->getInnerKeys(),
				$owner,
				static fn (string $relationName, string $sourceField, int|string $index): RelationPersistenceException => new RelationPersistenceException(sprintf(
					"Relation '%s' through mapping is missing a target field for %s field '%s'.",
					$relationName,
					'owner',
					$sourceField,
				)),
			),
			$this->keys->buildValues(
				$relation->getName(),
				$relation->getOuterKeys(),
				$relation->getThrough()->getOuterKeys(),
				$target,
				static fn (string $relationName, string $sourceField, int|string $index): RelationPersistenceException => new RelationPersistenceException(sprintf(
					"Relation '%s' through mapping is missing a target field for %s field '%s'.",
					$relationName,
					'target',
					$sourceField,
				)),
			),
		);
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
