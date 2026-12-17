<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use InvalidArgumentException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Relation\RelationChange;

final class RelationPersistencePlanner
{
	public static function resolvePlannerOrNull(RelationInterface $relation): ?RelationPersistencePlannerInterface
	{
		if ($relation->getPersistencePlanner() === null) {
			return null;
		}

		return self::resolvePlanner($relation);
	}

	public static function requiresBaselineForExistingOwner(RelationInterface $relation): bool
	{
		$planner = self::resolvePlannerOrNull($relation);

		return $planner instanceof BaselineRequiredPlannerInterface
			&& $planner->requiresBaselineForExistingOwner($relation);
	}

	public static function resolvePlanner(RelationInterface $relation): RelationPersistencePlannerInterface
	{
		try {
			$plannerClass = $relation->getPersistencePlanner();
		} catch (InvalidArgumentException $exception) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' has an invalid persistence planner.",
				$relation->getName(),
			), 0, $exception);
		}

		if ($plannerClass === null) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no configured persistence planner.",
				$relation->getName(),
			));
		}

		$planner = new $plannerClass();
		if (! $planner instanceof RelationPersistencePlannerInterface) {
			throw new RelationPersistenceException(sprintf(
				"Relation persistence planner '%s' must implement %s.",
				$plannerClass,
				RelationPersistencePlannerInterface::class,
			));
		}

		return $planner;
	}

	public static function resolveRelation(RelationChange $change): RelationInterface
	{
		$relations = $change->getOwner()->getCollection()->getRelations();
		if (! $relations->has($change->getRelationName())) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no relation definition.",
				$change->getRelationName(),
			));
		}

		try {
			return $relations->get($change->getRelationName());
		} catch (RelationException $exception) {
			throw new RelationPersistenceException(sprintf(
				"Changed relation '%s' has no relation definition.",
				$change->getRelationName(),
			), 0, $exception);
		}
	}
}
