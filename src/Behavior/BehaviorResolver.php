<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\HooksInterface;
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
	private readonly BehaviorSet $runtime;

	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	private array $registry = [];
	/** @var array<class-string, array<string, mixed>> */
	private array $global = [];

	/** @var WeakMap<OperationContext, BehaviorHandlers> */
	private WeakMap $operationHandlers;

	/** @param list<class-string>|null $disabled Null disables all behavior dispatch. */
	public function __construct(
		?ServiceResolverInterface $services = null,
		private readonly ?array $disabled = [],
		?BehaviorSet $behaviors = null,
		private readonly bool $authorized = false,
	) {
		$this->services = $services ?? new SimpleServiceResolver();
		$this->runtime = $behaviors ?? BehaviorSet::empty();
		foreach ($this->runtime->getRegistrations() as $class => $options) {
			if (is_a($class, RegistryBehavior::class, true)) {
				$this->registry[$class] = $options;
			} elseif (is_a($class, Behavior::class, true) || is_a($class, WriteBehaviorInterface::class, true)) {
				$this->global[$class] = $options;
			}
		}
		$this->operationHandlers = new WeakMap();
	}

	public function getBehaviors(): BehaviorSet
	{
		return $this->runtime;
	}

	/** Write-only registrations never require a read middleware pipeline. */
	public function hasActiveRuntimeBehaviors(Registry $registry): bool
	{
		foreach ($this->activeRegistrations($this->runtime->getRegistrations()) as $class => $_) {
			if (is_a($class, Behavior::class, true) || is_a($class, RegistryBehavior::class, true)) {
				return true;
			}
		}
		foreach ($this->runtime->getCollections() as $name => $entries) {
			foreach ($this->activeRegistrations($entries) as $class => $_) {
				if (is_a($class, Behavior::class, true) && $registry->resolveCollection($name) !== null) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Check whether a collection's compiled metadata includes the given behavior.
	 *
	 * @param class-string<Behavior> $behavior
	 */
	public static function has(CollectionInterface $collection, string $behavior): bool
	{
		$collection->assertBuilt(self::class);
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
	 * @param class-string<Behavior|WriteBehaviorInterface> $behavior
	 */
	public function hasForCollection(CollectionInterface $collection, string $behavior): bool
	{
		return self::has($collection, $behavior)
			|| isset($this->runtime->getCollections()[$collection->getName()][$behavior])
			|| isset($this->global[$behavior]);
	}

	/**
	 * Check whether a registry has the given registry behavior via compiled metadata or runtime registration.
	 *
	 * @param class-string<RegistryBehavior> $behavior
	 */
	public function hasForRegistry(Registry $registry, string $behavior): bool
	{
		return self::hasOnRegistry($registry, $behavior)
			|| isset($this->registry[$behavior]);
	}

	public function operationFor(
		CollectionInterface $collection,
		UnitEnum $permission,
		?OperationContext $context = null,
	): ?Action {
		$collection->assertBuilt(self::class);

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
	 * even when backed by transient factories.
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
		$scope = $this->handlersFor($context);
		$handlers = [];
		foreach ($this->registryRegistrations($registry) as $class => $options) {
			$handlers[] = [$scope->resolve($class), $options];
		}

		return $handlers;
	}

	/**
	 * @return list<array{Behavior, array<string, mixed>}>
	 */
	public function forCollection(CollectionInterface $collection, ?OperationContext $context = null): array
	{
		$scope = $this->handlersFor($context);
		$handlers = [];
		foreach ($this->collectionRegistrations($collection) as $class => $options) {
			if (is_a($class, Behavior::class, true)) {
				$handlers[] = [$scope->resolve($class), $options];
			}
		}

		return $handlers;
	}

	/**
	 * @internal
	 * @param Closure(string): ?CollectionInterface $collection
	 * @param Closure(): DataRuntime $runtime
	 */
	public function forAttempt(HookRegistry $base, Closure $collection, Closure $runtime, mixed $user): HookRegistry
	{
		$handlers = new BehaviorHandlers($this->services);
		$hooks = $base->forAttempt(function (string $name, HooksInterface $hooks) use ($runtime, $user, $handlers, $collection): void {
			$owner = $collection($name);
			if ($owner === null) {
				return;
			}
			$registrations = $this->registryRegistrations($owner->getRegistry()) + $this->collectionRegistrations($owner);
			foreach ($registrations as $class => $options) {
				if (is_a($class, WriteBehaviorInterface::class, true)) {
					$handlers->resolve($class)->register($hooks, $owner, $options, $user, $runtime());
				}
			}
		});
		foreach ($this->activeRegistrations($this->runtime->getRegistrations()) as $class => $options) {
			if (is_a($class, FlushBehaviorInterface::class, true)) {
				$handlers->resolve($class)->registerFlush($hooks, $options, $user);
			}
		}

		return $hooks;
	}

	/** @return array<class-string<RegistryBehavior>, array<string, mixed>> */
	private function registryRegistrations(Registry $registry): array
	{
		$compiled = BehaviorHandlers::registrations($registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []), RegistryBehavior::class);

		return $this->activeRegistrations($this->authorized ? $compiled + $this->registry : array_replace($compiled, $this->registry));
	}

	/** @return array<class-string, array<string, mixed>> */
	private function collectionRegistrations(CollectionInterface $collection): array
	{
		$collection->assertBuilt(self::class);
		$compiled = BehaviorHandlers::registrations($collection->getMetadata(DefinitionMetadata::BEHAVIORS, []), Behavior::class);
		$local = $this->runtime->getCollections()[$collection->getName()] ?? [];
		$entries = $this->authorized ? $compiled + $local : array_replace($compiled, $local);

		return $this->activeRegistrations(array_replace($this->global, $entries));
	}

	/**
	 * @template T of object
	 * @param array<class-string<T>, array<string, mixed>> $specs
	 * @return array<class-string<T>, array<string, mixed>>
	 */
	private function activeRegistrations(array $specs): array
	{
		return $this->disabled === null ? [] : array_diff_key($specs, array_flip($this->disabled));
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
