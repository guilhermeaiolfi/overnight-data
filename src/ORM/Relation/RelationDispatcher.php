<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Record\Record;
use ON\Data\ORM\Record\RecordStore;
use ON\Data\ORM\Relation\Loading\RecordStoreRowIndex;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use function ON\Data\ORM\Support\collectionFieldColumn;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use RuntimeException;
use function sprintf;

final class RelationDispatcher
{
	/**
	 * @param list<int|string> $ownerKeyValues
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public static function loadInto(
		RelationInterface $relation,
		array $ownerKeyValues,
		SelectQuery $query,
		?Record $owner,
		RecordStore $memory,
	): array {
		$key = $owner?->primaryKeyMap();
		$result = $query->fetchRelationByKey(
			$relation->getName(),
			$ownerKeyValues,
			$key === null ? null : $owner->collection->getKeyFromRecord($key),
		);

		$target = $relation->getCollection();

		return $memory->atomicRead(static function () use ($result, $target, $memory): array {
			$records = [];
			foreach ($result['rows'] as $row) {
				$fields = [];
				foreach ($row as $name => $value) {
					$fields[collectionFieldColumn($target, $name)] = $value;
				}
				$records[] = $memory->ingest($target, $fields);
			}
			$memory->observe($result['observations']);

			// Use this read's observations, even when a complete older index survives.
			$coverage = RelationCoverage::Unknown;
			foreach ($result['observations'] as $observation) {
				foreach ($observation['slices'] as $slice) {
					$coverage = $slice['coverage'];
					if ($coverage !== RelationCoverage::Full) {
						break 2;
					}
				}
			}

			return ['members' => $records, 'coverage' => $coverage];
		});
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public static function navigate(
		RelationInterface $relation,
		Record $owner,
		RecordStore $memory,
		?ServiceResolverInterface $services = null,
	): array {
		$navigator = RelationMetadataResolver::navigatorFor($relation, $services);

		return $navigator?->navigate($relation, $owner, new RecordStoreRowIndex($memory))
			?? ['members' => [], 'coverage' => RelationCoverage::Unknown];
	}

	public static function plan(
		RelationInterface $relation,
		RelationMutation $mutation,
		RecordStore $memory,
		Attempt $attempt,
		?ServiceResolverInterface $services = null,
	): void {
		$planner = RelationMetadataResolver::plannerFor($relation, $services)
			?? throw new RuntimeException(sprintf(
				"Relation '%s.%s' (%s) is read-only or has no configured planner.",
				relationOwnerCollection($relation)->getName(),
				$relation->getName(),
				$relation::class,
			));

		$planner->plan($relation, $mutation, $memory, $attempt);
	}
}
