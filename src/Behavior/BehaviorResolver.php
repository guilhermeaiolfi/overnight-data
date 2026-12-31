<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use ReflectionClass;
use UnitEnum;
use WeakMap;

/**
 * Resolves compiled and runtime-only behaviors, runs operation middleware pipelines,
 * and keeps resolved handler instances stable within a read or a session flush.
 */
final class BehaviorResolver
{
	private ServiceResolverInterface $services;

	private readonly RuntimeBehaviors $runtime;

	/** @var WeakMap<OperationContext, BehaviorHandlers> */
	private WeakMap $operationHandlers;

	/** @param list<class-string>|null $disabled Null disables all behavior dispatch. */
	public function __construct(
		?ServiceResolverInterface $services = null,
		private ?array $disabled = [],
	) {
		$this->services = $services ?? new SimpleServiceResolver();
		$this->runtime = new RuntimeBehaviors();
		$this->operationHandlers = new WeakMap();
	}

	/**
	 * Create an isolated resolver view that shares runtime-only behavior registrations
	 * while keeping independent service bindings, disabled handlers, and operation-local state.
	 *
	 * @param list<class-string>|null $disabled Null disables all behavior dispatch.
	 */
	public function derive(ServiceResolverInterface $services, ?array $disabled = []): self
	{
		$derived = clone $this;
		$derived->services = $services;
		$derived->disabled = $disabled;
		$derived->operationHandlers = new WeakMap();

		return $derived;
	}

	/** @internal */
	public function getServices(): ServiceResolverInterface
	{
		return $this->services;
	}

	/**
	 * Check whether any non-disabled runtime-only behavior applies to the given registry.
	 */
	public function hasActiveRuntimeBehaviors(Registry $registry): bool
	{
		if ($this->disabled === null) {
			return false;
		}

		foreach ($this->runtime->registry as $class => $_) {
			if (! in_array($class, $this->disabled, true)) {
				return true;
			}
		}

		foreach ($this->runtime->collections as $collectionName => $behaviors) {
			if ($registry->resolveCollection($collectionName) === null) {
				continue;
			}
			foreach ($behaviors as $class => $_) {
				if (! in_array($class, $this->disabled, true)) {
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
	 * @param class-string<Behavior> $behavior
	 */
	public function hasForCollection(CollectionInterface $collection, string $behavior): bool
	{
		return self::has($collection, $behavior)
			|| array_key_exists($behavior, $this->runtime->collections[$collection->getName()] ?? []);
	}

	/**
	 * Check whether a registry has the given registry behavior via compiled metadata or runtime registration.
	 *
	 * @param class-string<RegistryBehavior> $behavior
	 */
	public function hasForRegistry(Registry $registry, string $behavior): bool
	{
		return self::hasOnRegistry($registry, $behavior)
			|| array_key_exists($behavior, $this->runtime->registry);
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
			$collection->assertBuilt(self::class);
			$collectionName = $collection->getName();
		} else {
			$collectionName = trim($collection);
			if ($collectionName === '') {
				throw new InvalidArgumentException('Collection name cannot be empty.');
			}
		}

		BehaviorHandlers::registrations([$behavior => $options], Behavior::class);
		$this->runtime->collections[$collectionName][$behavior] = $options;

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
		$this->runtime->registry[$behavior] = $options;

		return $this;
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
			$handlers[] = [$scope->get($class), $options];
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
			$handlers[] = [$scope->get($class), $options];
		}

		return $handlers;
	}

	/**
	 * @internal
	 * @param Closure(): DataRuntime $runtime
	 * @param array<class-string<Behavior>, array<string, mixed>> $defaults
	 * @return Closure(CollectionInterface, HookRegistry): array<class-string, true>
	 */
	public function writeHookInstaller(Closure $runtime, mixed $user, array $defaults = []): Closure
	{
		$handlers = new BehaviorHandlers($this->services);
		$defaults = $this->activeRegistrations($defaults);

		return function (CollectionInterface $collection, HookRegistry $hooks) use ($runtime, $user, $handlers, $defaults): array {
			$registered = [];
			$name = $collection->getName();
			$registrations = $this->registryRegistrations($collection->getRegistry()) + $this->collectionRegistrations($collection);
			foreach (array_replace($defaults, $registrations) as $class => $options) {
				if (! is_a($class, WriteBehaviorInterface::class, true)) {
					continue;
				}
				$handler = $handlers->get($class);
				$count = $hooks->collectionHandlerCount($name);
				$handler->register($hooks->forCollection($collection), $collection, $options, $user, $runtime());
				if ($hooks->collectionHandlerCount($name) > $count) {
					$registered[$class] = true;
				}
			}

			return $registered;
		};
	}

	/**
	 * @internal Reject legacy write lifecycle methods that the ORM persistence session cannot dispatch.
	 * @param array<class-string, true> $registered
	 */
	public function assertSupportsSessionWrites(CollectionInterface $collection, array $registered = []): void
	{
		$registrations = [
			RegistryBehavior::class => $this->registryRegistrations($collection->getRegistry()),
			Behavior::class => $this->collectionRegistrations($collection),
		];
		foreach ($registrations as $base => $specs) {
			foreach ($specs as $class => $_) {
				if (isset($registered[$class])) {
					continue;
				}
				$handler = new ReflectionClass($class);
				foreach (['handle', 'beforeFlush', 'planOperation', 'transform', 'beforeCommit', 'afterCommit', 'afterFlushCommit', 'afterFlushRollback'] as $method) {
					if ($handler->hasMethod($method) && $handler->getMethod($method)->getDeclaringClass()->getName() !== $base) {
						throw new LogicException(sprintf(
							"Cannot write to collection '%s' through ORM Persistence Session while legacy behavior %s::%s() is active.",
							$collection->getName(),
							$class,
							$method,
						));
					}
				}
			}
		}
	}

	/** @return array<class-string<RegistryBehavior>, array<string, mixed>> */
	private function registryRegistrations(Registry $registry): array
	{
		return $this->activeRegistrations(array_replace(
			BehaviorHandlers::registrations($registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []), RegistryBehavior::class),
			$this->runtime->registry,
		));
	}

	/** @return array<class-string<Behavior>, array<string, mixed>> */
	private function collectionRegistrations(CollectionInterface $collection): array
	{
		$collection->assertBuilt(self::class);

		return $this->activeRegistrations(array_replace(
			BehaviorHandlers::registrations($collection->getMetadata(DefinitionMetadata::BEHAVIORS, []), Behavior::class),
			$this->runtime->collections[$collection->getName()] ?? [],
		));
	}

	/**
	 * @template T of Behavior|RegistryBehavior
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
