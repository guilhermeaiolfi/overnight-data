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
use ON\Data\ORM\Relation\Loading\BelongsToLoader;
use ON\Data\ORM\Relation\Loading\HasManyLoader;
use ON\Data\ORM\Relation\Loading\HasOneLoader;
use ON\Data\ORM\Relation\Loading\ManyToManyLoader;
use ON\Data\ORM\Relation\Loading\RelationLoaderInterface;
use ON\Data\ORM\Relation\Planning\BelongsToPlanner;
use ON\Data\ORM\Relation\Planning\HasManyPlanner;
use ON\Data\ORM\Relation\Planning\HasOnePlanner;
use ON\Data\ORM\Relation\Planning\ManyToManyPlanner;
use ON\Data\ORM\Relation\Planning\RelationPlannerInterface;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use RuntimeException;
use function sprintf;

/** Resolves in-memory navigation and write planning for the session. */
final class RelationMetadataResolver
{
	public static function navigatorFor(
		RelationInterface $relation,
		?ServiceResolverInterface $services = null,
	): ?RelationLoaderInterface {
		$class = self::nativeNavigatorClass($relation) ?? LoaderResolver::loaderClass($relation);

		return $class !== null && is_a($class, RelationLoaderInterface::class, true)
			? self::instantiate($class, RelationLoaderInterface::class, $relation, $services)
			: null;
	}

	public static function hasNativeNavigator(RelationInterface $relation): bool
	{
		return self::nativeNavigatorClass($relation) !== null;
	}

	/** @return class-string<RelationLoaderInterface>|null */
	private static function nativeNavigatorClass(RelationInterface $relation): ?string
	{
		$class = match ($relation::class) {
			BelongsToRelation::class => BelongsToLoader::class,
			HasManyRelation::class => HasManyLoader::class,
			HasOneRelation::class => HasOneLoader::class,
			M2MRelation::class => ManyToManyLoader::class,
			default => null,
		};

		return $class !== null && LoaderResolver::isNative($relation) ? $class : null;
	}

	public static function plannerFor(
		RelationInterface $relation,
		?ServiceResolverInterface $services = null,
	): ?RelationPlannerInterface {
		$class = self::plannerClass($relation, relationOwnerCollection($relation));

		return $class === null ? null : self::instantiate($class, RelationPlannerInterface::class, $relation, $services);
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

	/**
	 * @template T of object
	 * @param class-string<T> $expectedInterface
	 * @return T
	 */
	private static function instantiate(
		string $class,
		string $expectedInterface,
		RelationInterface $relation,
		?ServiceResolverInterface $services,
	): object {
		$resolver = $services ?? new SimpleServiceResolver();
		$instance = $resolver->resolve($class);

		if (! $instance instanceof $expectedInterface) {
			throw new RuntimeException(sprintf(
				"Resolved service '%s' for relation '%s.%s' must implement %s.",
				$class,
				relationOwnerCollection($relation)->getName(),
				$relation->getName(),
				$expectedInterface,
			));
		}

		return $instance;
	}
}
