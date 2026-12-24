<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ArgumentCountError;
use LogicException;
use ON\Data\Definition\Internal\RelationMetadata;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Support\ServiceResolverInterface;
use ReflectionClass;
use ReflectionException;

final class LoaderResolver
{
	private const array NATIVE_LOADERS = [
		BelongsToRelation::class => BelongsToLoader::class,
		FirstOfManyRelation::class => FirstOfManyLoader::class,
		HasManyRelation::class => HasManyLoader::class,
		HasOneRelation::class => HasOneLoader::class,
		M2MRelation::class => M2MLoader::class,
		MorphToRelation::class => MorphToLoader::class,
	];

	public static function resolve(RelationRef $ref, ?ServiceResolverInterface $services): LoaderInterface
	{
		$loader = self::loaderClass($ref->getDefinition())
			?? throw RelationLoaderException::missingLoader($ref);

		if ($services !== null) {
			/** @var object $instance */
			$instance = $services->resolve($loader);
			if (! $instance instanceof LoaderInterface) {
				throw RelationLoaderException::invalidLoaderClass($ref, $loader, 'resolved service must implement ' . LoaderInterface::class . '.');
			}

			return $instance;
		}

		try {
			$reflection = new ReflectionClass($loader);

			if (! $reflection->isInstantiable()) {
				throw RelationLoaderException::invalidLoaderClass($ref, $loader, 'class is not instantiable.');
			}

			$constructor = $reflection->getConstructor();

			if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
				throw RelationLoaderException::invalidLoaderClass(
					$ref,
					$loader,
					'constructor must not require arguments.',
				);
			}

			return $reflection->newInstance();
		} catch (RelationLoaderException $exception) {
			throw $exception;
		} catch (LogicException|ReflectionException|ArgumentCountError $exception) {
			throw RelationLoaderException::invalidLoaderClass($ref, $loader, $exception->getMessage());
		}
	}

	/** @return class-string<LoaderInterface>|null */
	public static function loaderClass(RelationInterface $relation): ?string
	{
		$loader = RelationMetadata::resolve(
			$relation,
			'query.loader',
			'query.loaders.',
			self::NATIVE_LOADERS[$relation::class] ?? null,
		);
		if ($loader === null) {
			return null;
		}

		if (! is_string($loader) || ! class_exists($loader) || ! is_a($loader, LoaderInterface::class, true)) {
			throw RelationLoaderException::invalidLoader($relation, $loader);
		}

		return $loader;
	}

	public static function isNative(RelationInterface $relation): bool
	{
		$resolved = self::loaderClass($relation);

		return $resolved !== null && $resolved === (self::NATIVE_LOADERS[$relation::class] ?? null);
	}
}
