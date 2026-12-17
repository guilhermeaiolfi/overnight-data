<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Session;
use ON\Data\Schema\RelationLoadKnowledge;

/**
 * Loads relation baselines into a {@see Session} for existing owners without ever
 * inferring an empty baseline from a scope-restricted query.
 */
final class RelationBaselinePreparer
{
	public static function load(
		DataRuntime $runtime,
		Session $session,
		RecordState $ownerRecord,
		RelationInterface $relation,
	): ?RelationStateInterface {
		if ($ownerRecord->isNew() || ! $ownerRecord->hasKey()) {
			return $session->getRelations()->get($ownerRecord, $relation->getName());
		}

		$ownerCollection = $ownerRecord->getCollection();
		$targetCollection = $relation->getCollection();
		$query = $runtime->query($ownerCollection);
		$query->select(...array_map($query->field(...), $ownerCollection->getPrimaryKey()));
		$relRef = $query->relation($relation->getName());
		$relRef->select(...$targetCollection->getPrimaryKey());

		$restricted = $query->getScopeContext()->restrictsRelation($relation);
		$ownerRow = $query->fetchOne($ownerRecord->getKey());
		if (! is_array($ownerRow)) {
			// Owner row was not visible or missing; never infer an empty baseline.
			return $session->getRelations()->get($ownerRecord, $relation->getName());
		}

		$related = $ownerRow[$relation->getName()] ?? null;

		if ($relation->getCardinality()->isMany()) {
			$records = [];
			if (is_array($related)) {
				foreach ($related as $item) {
					if (is_array($item)) {
						$records[] = self::bindTargetRecord($session, $targetCollection, $item);
					}
				}
			}

			$state = $session->getRelations()->getOrCreateMany($ownerRecord, $relation->getName());
			$knowledge = $restricted
				? ($records === [] ? RelationLoadKnowledge::Unknown : RelationLoadKnowledge::Partial)
				: RelationLoadKnowledge::Full;
			$state->mergeBaseline($records, $knowledge);

			return $state;
		}

		$targetRecord = is_array($related)
			? self::bindTargetRecord($session, $targetCollection, $related)
			: null;
		$state = $session->getRelations()->getOrCreateOne($ownerRecord, $relation->getName());
		$known = $targetRecord !== null || ! $restricted;
		$state->mergeBaseline($targetRecord, $known);

		return $state;
	}

	/**
	 * @param array<string, mixed> $item
	 */
	private static function bindTargetRecord(
		Session $session,
		CollectionInterface $targetCollection,
		array $item,
	): RecordState {
		$keyValues = [];
		foreach ($targetCollection->getPrimaryKey() as $pkField) {
			$keyValues[$pkField] = $item[$pkField] ?? null;
		}
		$key = $targetCollection->getKey($keyValues);

		return $session->getRecords()->get($key)
			?? $session->getRecords()->bindClean(
				$key,
				$key->getValues(),
				sprintf(
					"Cannot load baseline for collection '%s' because key '%s' is already tracked as removed.",
					$targetCollection->getName(),
					$key->getDebugString(),
				),
			);
	}
}
