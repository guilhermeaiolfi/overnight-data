<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordNavigatorInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use RuntimeException;
use function sprintf;

final class RelationDispatcher
{
	/**
	 * @param list<scalar> $ownerKeyValues
	 * @return array{members: list<Record>, coverage: RelationCoverage}
	 */
	public static function loadInto(
		RelationInterface $relation,
		array $ownerKeyValues,
		SelectQuery $query,
		?Record $owner,
		RecordStore $recordStore,
	): array {
		return $recordStore->atomic(static fn () => $query->fetchRelationByKey(
			$relation->getName(),
			$ownerKeyValues,
			$owner?->getKey(),
			$recordStore,
		));
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public static function navigate(
		RelationInterface $relation,
		Record $owner,
		RecordIndexInterface $recordStore,
		ServiceResolverInterface $services,
	): array {
		$loader = LoaderResolver::getLoaderClass($relation);
		if ($loader !== null && is_a($loader, RecordNavigatorInterface::class, true)) {
			if ($recordStore->isDeleted($owner)) {
				return ['members' => [], 'coverage' => RelationCoverage::Unknown];
			}
			$navigator = $services->resolve($loader);
			if (! $navigator instanceof RecordNavigatorInterface) {
				throw new RuntimeException("Loader for '{$relation->getName()}' must resolve to a record navigator.");
			}

			return $navigator->navigate($relation, $owner, $recordStore);
		}

		$links = $loader !== null && is_a($loader, MatchesByKeyInterface::class, true) ? $relation->getRelationPath()->navigationPath() : [];

		return $recordStore->followPath($owner, $links);
	}

	public static function plan(
		RelationInterface $relation,
		RelationMutation $mutation,
		RecordStore $recordStore,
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

		$planner->plan($relation, $mutation, $recordStore, $attempt);
	}
}
