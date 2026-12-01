<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\SessionContext;

final class HasManyPersistencePlanner implements RelationEffectDescriberInterface
{
	private TrackedRecordResolver $records;
	private ForeignKeyWriter $keys;

	public function __construct(?TrackedRecordResolver $records = null, ?ForeignKeyWriter $keys = null)
	{
		$this->records = $records ?? new TrackedRecordResolver();
		$this->keys = $keys ?? new ForeignKeyWriter();
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		$this->describeEffects($context->getSession(), $relation, $change)->applyTo($context);
	}

	public function describeEffects(
		SessionContext $context,
		RelationInterface $relation,
		RelationStateInterface $change,
	): RelationPlannedEffects {
		if (! $change instanceof ToManyRelationState) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a related collection to use %s.",
				$change->getRelationName(),
				self::class,
			));
		}

		$collection = $change;
		if (! $relation instanceof HasManyRelation) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' must be a has-many relation to use %s.",
				$collection->getRelationName(),
				self::class,
			));
		}

		$owner = $collection->getOwner();
		$recordWrites = [];
		$deletedRecords = [];

		foreach ($collection->getAdded() as $item) {
			$child = $this->records->resolveInSession($context, $relation, $item, 'child');
			$recordWrites[] = new PlannedRecordWrite($child, $this->keys->buildOwnerKeyValues($relation, $owner));
		}

		foreach ($collection->getRemoved() as $item) {
			$child = $this->records->resolveInSession($context, $relation, $item, 'child');
			if ($relation->isExclusive()) {
				$deletedRecords[] = $child;

				continue;
			}

			if (! $relation->isNullable()) {
				throw new RelationPersistenceException(sprintf(
					"Relation '%s' on owner collection '%s' cannot remove child by nulling outer keys because the relation is not nullable.",
					$relation->getName(),
					$owner->getCollection()->getName(),
				));
			}

			$recordWrites[] = new PlannedRecordWrite($child, $this->keys->buildNullValues($relation->getOuterKeys()));
		}

		return new RelationPlannedEffects(
			recordWrites: $recordWrites,
			deletedRecords: $deletedRecords,
		);
	}
}
