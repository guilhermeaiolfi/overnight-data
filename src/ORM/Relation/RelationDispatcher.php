<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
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

		return $recordStore->followPath($owner, self::keyNavigationPath($relation));
	}

	/**
	 * Structural links whose membership can be derived from and written back to RecordStore key slices.
	 *
	 * @return list<RelationSchema>
	 */
	public static function keyNavigationPath(RelationInterface $relation): array
	{
		$loader = LoaderResolver::getLoaderClass($relation);

		return $loader !== null && is_a($loader, MatchesByKeyInterface::class, true)
			? $relation->getRelationPath()->navigationPath()
			: [];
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
				$relation->getRelationPath()->getSource()->getName(),
				$relation->getName(),
				$relation::class,
			));

		Planning::relation($planner, $relation, $mutation, $recordStore, $attempt);
	}
}
