<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\AttemptView;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordNavigatorInterface;
use ON\Data\Record\RecordStore;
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
		return $memory->atomic(static fn () => $query->fetchRelationByKey(
			$relation->getName(),
			$ownerKeyValues,
			$owner?->key(),
			$memory,
		));
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public static function navigate(
		RelationInterface $relation,
		Record $owner,
		RecordIndexInterface $memory,
		ServiceResolverInterface $services,
	): array {
		$loader = LoaderResolver::loaderClass($relation);
		if ($loader !== null && is_a($loader, RecordNavigatorInterface::class, true)) {
			$navigator = $services->resolve($loader);
			if (! $navigator instanceof RecordNavigatorInterface) {
				throw new RuntimeException("Loader for '{$relation->getName()}' must resolve to a record navigator.");
			}

			return $navigator->navigate($relation, $owner, $memory);
		}

		$links = $loader !== null && is_a($loader, MatchesByKeyInterface::class, true) ? $relation->getRelationPath()->navigationPath() : [];

		return $memory->followPath($owner, $links);
	}

	public static function plan(
		RelationInterface $relation,
		RelationMutation $mutation,
		AttemptView $view,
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

		$planner->plan($relation, $mutation, $view, $attempt);
	}
}
