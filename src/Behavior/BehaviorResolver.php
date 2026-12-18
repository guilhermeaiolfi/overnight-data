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
use UnitEnum;
use WeakMap;

/**
 * Resolves compiled and runtime-only behaviors, runs operation middleware pipelines,
 * and keeps resolved handler instances stable within a read or a session flush.
 */
final class BehaviorResolver
{
	private readonly ServiceResolverInterface $services;

	/** @var array<string, array<class-string<Behavior>, array<string, mixed>>> */
	private array $runtimeCollectionBehaviors = [];

	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	private array $runtimeRegistryBehaviors = [];

	/** @var WeakMap<OperationContext, BehaviorHandlers> */
	private WeakMap $operationHandlers;

	/** @param list<class-string>|null $disabled Null disables all behavior dispatch. */
	public function __construct(?ServiceResolverInterface $services = null, private readonly ?array $disabled = [])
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

		BehaviorHandlers::registrations([$behavior => $options], Behavior::class);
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
		BehaviorHandlers::registrations([$behavior => $options], RegistryBehavior::class);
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

	/** @internal Root operations in the same flush share their participating handlers. */
	public function shareHandlers(OperationContext $first, OperationContext $other): void
	{
		$this->operationHandlers[$other] = $this->handlersFor($first);
	}

	/**
	 * Execute the ordered behavior handle() middleware pipeline for the context's collection.
	 *
	 * Resolved handler instances remain stable for the lifetime of this {@see OperationContext}
	 * even when backed by transient factories. Roots in one flush share handlers.
	 *
	 * @template T
	 * @param Closure(): T $next
	 * @return T
	 */
	public function run(OperationContext $context, Closure $next): mixed
	{
		foreach (array_reverse($this->forCollection($context->collection, $context)) as [$handler, $options]) {
			$next = static fn (): mixed => $handler->handle($context, $next, $options);
		}
		foreach (array_reverse($this->forRegistry($context->collection->getRegistry(), $context)) as [$handler, $options]) {
			$next = static fn (): mixed => $handler->handle($context, $next, $options);
		}

		return $next();
	}

	/**
	 * @return list<array{RegistryBehavior, array<string, mixed>}>
	 */
	public function forRegistry(Registry $registry, ?OperationContext $context = null): array
	{
		$specs = array_replace(
			BehaviorHandlers::registrations($registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []), RegistryBehavior::class),
			$this->runtimeRegistryBehaviors,
		);

		$scope = $this->handlersFor($context);
		$handlers = [];
		foreach ($specs as $class => $options) {
			if ($this->disabled === null || in_array($class, $this->disabled, true)) {
				continue;
			}
			$handlers[] = [$scope->get($class), $options];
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
			BehaviorHandlers::registrations($collection->getMetadata(DefinitionMetadata::BEHAVIORS, []), Behavior::class),
			$this->runtimeCollectionBehaviors[$collection->getName()] ?? [],
		);

		$scope = $this->handlersFor($context);
		$handlers = [];
		foreach ($specs as $class => $options) {
			if ($this->disabled === null || in_array($class, $this->disabled, true)) {
				continue;
			}
			$handlers[] = [$scope->get($class), $options];
		}

		return $handlers;
	}

	/**
	 * Pass the same context to all lookups for an operation, including rollback.
	 * Unscoped lookups are independent even while another operation is suspended.
	 */
	private function handlersFor(?OperationContext $context): BehaviorHandlers
	{
		if ($context === null) {
			return new BehaviorHandlers($this->services);
		}

		return $this->operationHandlers[$context] ??= new BehaviorHandlers($this->services);
	}
}
