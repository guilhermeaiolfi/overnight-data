<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Internal\RelationMetadata;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Definition\Relation\PivotEndpoint;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\RelationRef;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

final class LoaderResolver
{
	private const array DEFAULT_LOADERS = [
		BelongsToRelation::class => BelongsToLoader::class,
		PivotEndpoint::class => BelongsToLoader::class,
		FirstOfManyRelation::class => FirstOfManyLoader::class,
		HasManyRelation::class => HasManyLoader::class,
		HasOneRelation::class => HasOneLoader::class,
		M2MRelation::class => M2MLoader::class,
		MorphToRelation::class => MorphToLoader::class,
	];

	public static function resolve(RelationRef $ref, ContainerInterface $container, ?RelationInterface $role = null): LoaderInterface
	{
		$loader = self::getLoaderClass($role ?? $ref->getDefinition())
			?? throw RelationLoaderException::missingLoader($ref);

		try {
			$instance = $container->get($loader);
		} catch (NotFoundExceptionInterface $exception) {
			throw RelationLoaderException::invalidLoaderClass($ref, $loader, $exception->getMessage());
		}

		if (! $instance instanceof LoaderInterface) {
			throw RelationLoaderException::invalidLoaderClass($ref, $loader, 'resolved service must implement ' . LoaderInterface::class . '.');
		}

		return $instance;
	}

	/** @return class-string<LoaderInterface>|null */
	public static function getLoaderClass(RelationInterface $relation): ?string
	{
		$loader = RelationMetadata::resolve(
			$relation,
			'query.loader',
			'query.loaders.',
			self::DEFAULT_LOADERS[$relation::class] ?? null,
		);
		if ($loader === null) {
			return null;
		}

		if (! is_string($loader) || ! class_exists($loader) || ! is_a($loader, LoaderInterface::class, true)) {
			throw RelationLoaderException::invalidLoader($relation, $loader);
		}

		return $loader;
	}
}
