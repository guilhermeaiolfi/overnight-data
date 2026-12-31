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
use ON\Data\Hook\Binding;
use ON\Data\Hook\HookDispatcher;
use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;
use ON\Data\Operation\Action;
use ON\Data\Operation\Middleware;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\OperationHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\Support\SimpleContainer;
use Psr\Container\ContainerInterface;
use UnitEnum;

/** Resolves only subscribed handlers. The container owns their lifetime. */
final class BehaviorResolver
{
	private readonly ContainerInterface $container;
	private readonly BehaviorSet $runtime;

	/** @param list<class-string>|null $disabled Null disables all behavior dispatch. */
	public function __construct(
		?ContainerInterface $container = null,
		private readonly ?array $disabled = [],
		?BehaviorSet $behaviors = null,
		private readonly bool $authorized = false,
	) {
		$this->container = $container ?? new SimpleContainer();
		$this->runtime = $behaviors ?? BehaviorSet::empty();
	}

	public function getBehaviors(): BehaviorSet
	{
		return $this->runtime;
	}

	/** Only operation hooks need a read pipeline. A nested source may introduce its own scopes. */
	public function appliesTo(Registry $registry): bool
	{
		if ($this->hasOperationHooks($this->registryRegistrations($registry))
			|| $this->hasOperationHooks($this->activeRegistrations($this->runtime->getRegistrations()))) {
			return true;
		}
		foreach ($registry->allCollections() as $collection) {
			if ($this->hasOperationHooks($this->collectionRegistrations($collection))) {
				return true;
			}
		}

		return false;
	}

	private function hasOperationHooks(array $registrations): bool
	{
		foreach ($registrations as $class => $_) {
			if (Subscriptions::for($class)->operations !== []) {
				return true;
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
	 * @param class-string<Behavior> $behavior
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
			|| self::hasOnRegistry($collection->getRegistry(), $behavior)
			|| isset($this->runtime->getCollections()[$collection->getName()][$behavior])
			|| isset($this->runtime->getRegistrations()[$behavior]);
	}

	public function operationFor(CollectionInterface $collection, UnitEnum $permission, ?Metadata $metadata = null, mixed $user = null): ?Action
	{
		$collection->assertBuilt(self::class);
		if ($permission instanceof Action) {
			return null;
		}

		$metadata ??= new Metadata();
		$operation = null;
		foreach ($this->handlers(OperationHook::Permission, $collection, $user) as [$handler, $binding]) {
			$candidate = HookDispatcher::invoke($handler, $permission, new HookScope($metadata), $binding);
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
	 * @template T
	 * @param Closure(): T $next
	 * @return T
	 */
	public function run(OperationContext $context, Closure $next): mixed
	{
		foreach (array_reverse($this->handlers(OperationHook::Handle, $context->collection, $context->user)) as [$handler, $binding]) {
			$next = static fn (): mixed => HookDispatcher::invoke($handler, $context, new Middleware($context->metadata, $next), $binding);
		}

		return $next();
	}

	/** @internal @return list<array{Closure, Binding}> */
	public function handlers(OperationHook $point, CollectionInterface $collection, mixed $user): array
	{
		$collection->assertBuilt(self::class);
		$handlers = [];
		$global = $this->registryRegistrations($collection->getRegistry());
		foreach ($global + $this->collectionRegistrations($collection, $global) as $class => $options) {
			$methods = Subscriptions::for($class)->operations[$point->name] ?? [];
			if ($methods === []) {
				continue;
			}
			$service = $this->resolve($class);
			$binding = new Binding($collection, $options, $user);
			foreach ($methods as $method) {
				$handlers[] = [$service->{$method}(...), $binding];
			}
		}

		return $handlers;
	}

	/**
	 * @internal
	 * @param Closure(string): ?CollectionInterface $collection
	 * @param Closure(): DataRuntime $runtime
	 */
	public function forAttempt(HookRegistry $base, Closure $collection, Closure $runtime, mixed $user, ?Registry $registry): HookRegistry
	{
		$hooks = $base->forAttempt(function (string $name, HooksInterface $hooks) use ($runtime, $user, $collection): void {
			$owner = $collection($name);
			if ($owner !== null) {
				$global = $this->registryRegistrations($owner->getRegistry()) + $this->runtime->getFlushRegistrations();
				$this->install($hooks, $this->collectionRegistrations($owner, $global), $owner, $user, $runtime);
			}
		});
		$global = $registry === null ? [] : $this->registryRegistrations($registry);
		$flush = $this->activeRegistrations($this->runtime->getFlushRegistrations());
		$this->install($hooks, $this->authorized ? $global + $flush : array_replace($global, $flush), null, $user, $runtime);

		return $hooks;
	}

	/**
	 * @internal A before-flush handler bound the session's first registry.
	 * @return list<Closure> Newly subscribed handlers for the current phase.
	 */
	public function bindRegistry(HookRegistry $hooks, Registry $registry, Closure $runtime, mixed $user): array
	{
		$global = $this->registryRegistrations($registry);
		$flush = $this->runtime->getFlushRegistrations();
		if ($this->authorized) {
			foreach (array_intersect_key($global, $flush) as $class => $options) {
				if ($options !== $flush[$class]) {
					throw new LogicException("Bind the registry before flushing to use compiled options for '{$class}'.");
				}
			}
		}

		return $this->install($hooks, array_diff_key($global, $flush), null, $user, $runtime);
	}

	/** @return list<Closure> Before-flush handlers added by this group. */
	private function install(HooksInterface $hooks, array $registrations, ?CollectionInterface $collection, mixed $user, Closure $runtime): array
	{
		$before = [];
		foreach ($registrations as $class => $options) {
			$points = Subscriptions::for($class)->writes;
			if ($points === []) {
				continue;
			}
			$service = $this->resolve($class);
			$binding = new Binding($collection, $options, $user, $runtime);
			foreach ($points as [$point, $method]) {
				$handler = $binding->wrap($service->{$method}(...));
				$hooks->on($point, $handler);
				if ($point === FlushHook::Before) {
					$before[] = $handler;
				}
			}
		}

		return $before;
	}

	private function resolve(string $class): Behavior
	{
		$service = $this->container->get($class);
		if (! $service instanceof $class) {
			throw new InvalidArgumentException("Expected a '{$class}' handler, got " . get_debug_type($service));
		}

		return $service;
	}

	/** @return array<class-string<Behavior>, array<string, mixed>> */
	private function registryRegistrations(Registry $registry): array
	{
		$compiled = BehaviorSet::registrations($registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []));

		return $this->activeRegistrations($compiled);
	}

	/** @return array<class-string, array<string, mixed>> */
	private function collectionRegistrations(CollectionInterface $collection, array $session = []): array
	{
		$collection->assertBuilt(self::class);
		$compiled = BehaviorSet::registrations($collection->getMetadata(DefinitionMetadata::BEHAVIORS, []));
		$local = $this->runtime->getCollections()[$collection->getName()] ?? [];
		$entries = $this->authorized ? $compiled + $local : array_replace($compiled, $local);

		$active = $this->activeRegistrations(array_replace($this->runtime->getRegistrations(), $entries));
		foreach ($active as $class => $_) {
			BehaviorSet::validateCollection($class, $session);
		}

		return $active;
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
}
