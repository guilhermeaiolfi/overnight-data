<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use ReflectionClass;
use UnitEnum;
use WeakMap;

/**
 * Resolves compiled and runtime-only behaviors, runs operation middleware pipelines,
 * and keeps resolved handler instances stable within a single {@see OperationContext}.
 */
final class BehaviorResolver
{
	private readonly ServiceResolverInterface $services;

	/** @var array<string, array<class-string<Behavior>, array<string, mixed>>> */
	private array $runtimeCollectionBehaviors = [];

	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	private array $runtimeRegistryBehaviors = [];

	/** @var WeakMap<OperationContext, array<string, Behavior|RegistryBehavior>> */
	private WeakMap $operationHandlers;

	/** @var list<OperationContext> */
	private array $activeOperations = [];

	public function __construct(?ServiceResolverInterface $services = null)
	{
		$this->services = $services ?? new SimpleServiceResolver();
		$this->operationHandlers = new WeakMap();
	}

	/**
	 * Check whether a collection's compiled metadata includes the given behavior.
	 *
	 * @param class-string<Behavior> $behavior
	 */
	public static function has(CollectionInterface $collection, string $behavior): bool
	{
		RuntimeDefinition::assertBuilt($collection, self::class);
		$behaviors = $collection->getMetadata(DefinitionMetadata::BEHAVIORS);

		return is_array($behaviors) && array_key_exists($behavior, $behaviors);
	}

	/**
	 * Check whether a registry's compiled metadata includes the given registry behavior.
	 *
	 * @param class-string<RegistryBehavior> $behavior
	 */
	public static function hasOnRegistry(Registry $registry, string $behavior): bool
	{
		$behaviors = $registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS);

		return is_array($behaviors) && array_key_exists($behavior, $behaviors);
	}

	/**
	 * Check whether a collection has the given behavior via compiled metadata or runtime registration.
	 *
	 * @param class-string<Behavior> $behavior
	 */
	public function hasForCollection(CollectionInterface $collection, string $behavior): bool
	{
		return self::has($collection, $behavior)
			|| array_key_exists($behavior, $this->runtimeCollectionBehaviors[$collection->getName()] ?? []);
	}

	/**
	 * Check whether a registry has the given registry behavior via compiled metadata or runtime registration.
	 *
	 * @param class-string<RegistryBehavior> $behavior
	 */
	public function hasForRegistry(Registry $registry, string $behavior): bool
	{
		return self::hasOnRegistry($registry, $behavior)
			|| array_key_exists($behavior, $this->runtimeRegistryBehaviors);
	}

	/**
	 * Attach a collection behavior at runtime without mutating the sealed {@see Registry}.
	 *
	 * @param class-string<Behavior> $behavior
	 * @param array<string, mixed> $options
	 */
	public function registerForCollection(CollectionInterface|string $collection, string $behavior, array $options = []): self
	{
		if ($collection instanceof CollectionInterface) {
			RuntimeDefinition::assertBuilt($collection, self::class);
			$collectionName = $collection->getName();
		} else {
			$collectionName = trim($collection);
			if ($collectionName === '') {
				throw new InvalidArgumentException('Collection name cannot be empty.');
			}
		}

		self::assertConcreteClass($behavior, Behavior::class, "Invalid behavior '%s' for '{$collectionName}'.");
		$this->runtimeCollectionBehaviors[$collectionName][$behavior] = $options;

		return $this;
	}

	/**
	 * Attach a registry behavior at runtime without mutating the sealed {@see Registry}.
	 *
	 * @param class-string<RegistryBehavior> $behavior
	 * @param array<string, mixed> $options
	 */
	public function registerForRegistry(string $behavior, array $options = []): self
	{
		self::assertConcreteClass($behavior, RegistryBehavior::class, "Invalid registry behavior '%s'.");
		$this->runtimeRegistryBehaviors[$behavior] = $options;

		return $this;
	}

	public function operationFor(
		CollectionInterface $collection,
		UnitEnum $permission,
		?OperationContext $context = null,
	): ?Action {
		RuntimeDefinition::assertBuilt($collection, self::class);

		if ($permission instanceof Action) {
			return null;
		}

		$operation = null;
		foreach ($this->forRegistry($collection->getRegistry(), $context) as [$handler, $options]) {
			$candidate = $handler->operationFor($collection, $permission, $options);
			if ($candidate === null) {
				continue;
			}
			if ($operation !== null) {
				throw new LogicException("Multiple behaviors claim '{$permission->name}' on '{$collection->getName()}'.");
			}
			$operation = $candidate;
		}

		foreach ($this->forCollection($collection, $context) as [$handler, $options]) {
			$candidate = $handler->operationFor($permission, $options);
			if ($candidate === null) {
				continue;
			}
			if ($operation !== null) {
				throw new LogicException("Multiple behaviors claim '{$permission->name}' on '{$collection->getName()}'.");
			}
			$operation = $candidate;
		}

		return $operation;
	}

	/**
	 * Execute the ordered behavior handle() middleware pipeline for the context's collection.
	 *
	 * Resolved handler instances remain stable for the lifetime of this {@see OperationContext}
	 * even when backed by transient factories, without sharing state across operations.
	 *
	 * @template T
	 * @param Closure(): T $next
	 * @return T
	 */
	public function run(OperationContext $context, Closure $next): mixed
	{
		$this->activeOperations[] = $context;

		try {
			foreach (array_reverse($this->forCollection($context->collection, $context)) as [$handler, $options]) {
				$next = static fn (): mixed => $handler->handle($context, $next, $options);
			}
			foreach (array_reverse($this->forRegistry($context->collection->getRegistry(), $context)) as [$handler, $options]) {
				$next = static fn (): mixed => $handler->handle($context, $next, $options);
			}

			return $next();
		} finally {
			array_pop($this->activeOperations);
		}
	}

	/**
	 * @return list<array{RegistryBehavior, array<string, mixed>}>
	 */
	public function forRegistry(Registry $registry, ?OperationContext $context = null): array
	{
		$specs = array_replace(
			$this->compiledRegistryBehaviors($registry),
			$this->runtimeRegistryBehaviors,
		);

		$scope = $this->resolveScope($context);
		$handlers = [];
		foreach ($specs as $class => $options) {
			$handlers[] = [$this->resolveRegistryHandler($class, $scope), $options];
		}

		return $handlers;
	}

	/**
	 * @return list<array{Behavior, array<string, mixed>}>
	 */
	public function forCollection(CollectionInterface $collection, ?OperationContext $context = null): array
	{
		RuntimeDefinition::assertBuilt($collection, self::class);

		$specs = array_replace(
			$this->compiledCollectionBehaviors($collection),
			$this->runtimeCollectionBehaviors[$collection->getName()] ?? [],
		);

		$scope = $this->resolveScope($context);
		$handlers = [];
		foreach ($specs as $class => $options) {
			$handlers[] = [$this->resolveCollectionHandler($class, $collection->getName(), $scope), $options];
		}

		return $handlers;
	}

	private function resolveScope(?OperationContext $context): ?OperationContext
	{
		if ($context !== null) {
			return $context;
		}

		$count = count($this->activeOperations);

		return $count > 0 ? $this->activeOperations[$count - 1] : null;
	}

	/**
	 * @param class-string<RegistryBehavior> $class
	 */
	private function resolveRegistryHandler(string $class, ?OperationContext $scope): RegistryBehavior
	{
		if ($scope !== null && isset($this->operationHandlers[$scope][$class])) {
			$cached = $this->operationHandlers[$scope][$class];
			if ($cached instanceof RegistryBehavior) {
				return $cached;
			}
		}

		$handler = $this->services->resolve($class);
		if (! $handler instanceof RegistryBehavior) {
			throw new InvalidArgumentException(sprintf(
				"Invalid registry behavior '%s'; resolved %s.",
				$class,
				$handler::class,
			));
		}

		if ($scope !== null) {
			$map = $this->operationHandlers[$scope] ?? [];
			$map[$class] = $handler;
			$this->operationHandlers[$scope] = $map;
		}

		return $handler;
	}

	/**
	 * @param class-string<Behavior> $class
	 */
	private function resolveCollectionHandler(string $class, string $collectionName, ?OperationContext $scope): Behavior
	{
		if ($scope !== null && isset($this->operationHandlers[$scope][$class])) {
			$cached = $this->operationHandlers[$scope][$class];
			if ($cached instanceof Behavior) {
				return $cached;
			}
		}

		$handler = $this->services->resolve($class);
		if (! $handler instanceof Behavior) {
			throw new InvalidArgumentException(sprintf(
				"Invalid behavior '%s' for '%s'; resolved %s.",
				$class,
				$collectionName,
				$handler::class,
			));
		}

		if ($scope !== null) {
			$map = $this->operationHandlers[$scope] ?? [];
			$map[$class] = $handler;
			$this->operationHandlers[$scope] = $map;
		}

		return $handler;
	}

	/**
	 * @return array<class-string<RegistryBehavior>, array<string, mixed>>
	 */
	private function compiledRegistryBehaviors(Registry $registry): array
	{
		$raw = $registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS);
		if ($raw === null) {
			return [];
		}

		if (! is_array($raw)) {
			throw new InvalidArgumentException('Compiled registry behaviors metadata must be an array.');
		}

		/** @var array<class-string<RegistryBehavior>, array<string, mixed>> $result */
		$result = [];
		foreach ($raw as $class => $options) {
			if (! is_string($class)) {
				throw new InvalidArgumentException('Compiled registry behavior class must be a string.');
			}
			self::assertConcreteClass($class, RegistryBehavior::class, "Invalid registry behavior '%s'.");
			if (! is_array($options)) {
				throw new InvalidArgumentException("Options for registry behavior '{$class}' must be an array.");
			}
			$result[$class] = $options;
		}

		return $result;
	}

	/**
	 * @return array<class-string<Behavior>, array<string, mixed>>
	 */
	private function compiledCollectionBehaviors(CollectionInterface $collection): array
	{
		$raw = $collection->getMetadata(DefinitionMetadata::BEHAVIORS);
		if ($raw === null) {
			return [];
		}

		if (! is_array($raw)) {
			throw new InvalidArgumentException(sprintf(
				"Compiled behaviors metadata for collection '%s' must be an array.",
				$collection->getName(),
			));
		}

		/** @var array<class-string<Behavior>, array<string, mixed>> $result */
		$result = [];
		foreach ($raw as $class => $options) {
			if (! is_string($class)) {
				throw new InvalidArgumentException(sprintf(
					"Compiled behavior class for collection '%s' must be a string.",
					$collection->getName(),
				));
			}
			self::assertConcreteClass($class, Behavior::class, "Invalid behavior '%s' for '{$collection->getName()}'.");
			if (! is_array($options)) {
				throw new InvalidArgumentException(sprintf(
					"Options for behavior '%s' on collection '%s' must be an array.",
					$class,
					$collection->getName(),
				));
			}
			$result[$class] = $options;
		}

		return $result;
	}

	/**
	 * @param class-string $expectedBase
	 */
	private static function assertConcreteClass(string $class, string $expectedBase, string $messageTemplate): void
	{
		if (trim($class) === '' || ! is_a($class, $expectedBase, true) || (new ReflectionClass($class))->isAbstract()) {
			throw new InvalidArgumentException(sprintf($messageTemplate, $class));
		}
	}
}
