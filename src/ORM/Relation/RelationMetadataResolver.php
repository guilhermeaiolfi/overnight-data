<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use function class_exists;
use function get_debug_type;
use function is_a;
use function is_string;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Internal\RelationMetadata;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Relation\Planning\BelongsToPlanner;
use ON\Data\ORM\Relation\Planning\HasManyPlanner;
use ON\Data\ORM\Relation\Planning\HasOnePlanner;
use ON\Data\ORM\Relation\Planning\ManyToManyPlanner;
use ON\Data\ORM\Relation\Planning\RelationPlannerInterface;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use RuntimeException;
use function sprintf;

/** Resolves relation write planners for the session. */
final class RelationMetadataResolver
{
	public static function plannerFor(
		RelationInterface $relation,
		?ServiceResolverInterface $services = null,
	): ?RelationPlannerInterface {
		$class = self::plannerClass($relation, $relation->getRelationPath()->getSource());

		if ($class === null) {
			return null;
		}
		$planner = ($services ?? new SimpleServiceResolver())->resolve($class);
		if (! $planner instanceof RelationPlannerInterface) {
			throw new RuntimeException(sprintf(
				"Resolved service '%s' for relation '%s.%s' must implement %s.",
				$class,
				$relation->getRelationPath()->getSource()->getName(),
				$relation->getName(),
				RelationPlannerInterface::class,
			));
		}

		return $planner;
	}

	public static function hasPlanner(RelationInterface $relation): bool
	{
		$owner = $relation->getParent();

		return $owner instanceof CollectionInterface && self::plannerClass($relation, $owner) !== null;
	}

	/** @return class-string<RelationPlannerInterface>|null */
	private static function plannerClass(RelationInterface $relation, CollectionInterface $owner): ?string
	{
		$spec = RelationMetadata::resolve(
			$relation,
			'orm.planner',
			'orm.planners.',
			match ($relation::class) {
				BelongsToRelation::class => BelongsToPlanner::class,
				HasManyRelation::class => HasManyPlanner::class,
				HasOneRelation::class => HasOnePlanner::class,
				M2MRelation::class => ManyToManyPlanner::class,
				default => null,
			},
		);

		if ($spec !== null && (! is_string($spec) || ! class_exists($spec) || ! is_a($spec, RelationPlannerInterface::class, true))) {
			throw new RuntimeException(sprintf(
				"Invalid planner configured for relation '%s.%s': expected class-string implementing %s, got %s.",
				$owner->getName(),
				$relation->getName(),
				RelationPlannerInterface::class,
				is_string($spec) ? "'{$spec}'" : get_debug_type($spec),
			));
		}

		return $spec;
	}
}
