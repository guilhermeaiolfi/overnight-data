<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RelationOrigin;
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
		$result = $query->fetchRelationByKey($relation->getName(), $ownerKeyValues, $owner?->key());

		$target = RelationTarget::requireFixed($relation)->getCollection();

		return $memory->atomic(static function () use ($result, $target, $memory): array {
			$records = [];
			foreach ($result['rows'] as $row) {
				$records[] = $memory->ingest($target, $row);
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
		RecordIndexInterface $memory,
	): array {
		// A custom SQL loader can impose membership rules absent from the structural links.
		return LoaderResolver::isNative($relation)
			? $memory->followOrigin($owner, new RelationOrigin($relation))
			: ['members' => [], 'coverage' => RelationCoverage::Unknown];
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
