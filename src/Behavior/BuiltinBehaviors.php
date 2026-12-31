<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Definitions;
use ON\Data\Support\SimpleContainer;
use Psr\Container\ContainerInterface;

/**
 * Standalone service wiring for the built-in {@see Behavior} implementations.
 *
 * Registers explicit, magic-free factories on {@see SimpleContainer} using
 * {@see Clock}, {@see ActorId}, and {@see TenantResolverInterface}. It also registers
 * an optional {@see DataRuntimeProvider} service for consumers, preserves explicit
 * user overrides, and keeps {@see Definitions::build()} completely offline.
 */
final class BuiltinBehaviors
{
	/**
	 * Create a standalone {@see SimpleContainer} pre-wired for the built-in behaviors.
	 *
	 * A closure for `$runtime` defers database setup until the provider is used.
	 *
	 * @param DataRuntimeProvider|DataRuntime|(Closure(): DataRuntime)|null $runtime
	 * @param array<string, object|Closure> $bindings Additional or overriding service bindings.
	 */
	public static function container(
		DataRuntimeProvider|DataRuntime|Closure|null $runtime = null,
		?TenantResolverInterface $tenants = null,
		?Clock $clock = null,
		?ActorId $actors = null,
		array $bindings = [],
	): SimpleContainer {
		$container = new SimpleContainer($bindings);

		return self::register(
			$container,
			runtime: $runtime,
			tenants: $tenants,
			clock: $clock,
			actors: $actors,
		);
	}

	/**
	 * Register built-in behavior factories on an existing {@see SimpleContainer}
	 * without overwriting explicit behavior registrations already present in the container.
	 *
	 * @param DataRuntimeProvider|DataRuntime|(Closure(): DataRuntime)|null $runtime
	 */
	public static function register(
		SimpleContainer $container,
		DataRuntimeProvider|DataRuntime|Closure|null $runtime = null,
		?TenantResolverInterface $tenants = null,
		?Clock $clock = null,
		?ActorId $actors = null,
	): SimpleContainer {
		if ($clock !== null) {
			$container->instance(Clock::class, $clock);
		}
		if ($actors !== null) {
			$container->instance(ActorId::class, $actors);
		}
		if ($tenants !== null) {
			$container->instance(TenantResolverInterface::class, $tenants);
		}
		if ($runtime !== null) {
			$provider = $runtime instanceof DataRuntimeProvider ? $runtime : new DataRuntimeProvider($runtime);
			$container->instance(DataRuntimeProvider::class, $provider);
		}

		$factories = [
			FieldGenerators::class => static fn () => new FieldGenerators(),
			InverseRelations::class => static fn () => new InverseRelations(),
			Timestamps::class => static fn (ContainerInterface $container) => new Timestamps($container->get(Clock::class)),
			Blameable::class => static fn (ContainerInterface $container) => new Blameable($container->get(ActorId::class)),
			SoftDeletes::class => static fn (ContainerInterface $container) => new SoftDeletes($container->get(Clock::class)),
			TenantScoped::class => static fn (ContainerInterface $container) => new TenantScoped($container->get(TenantResolverInterface::class)),
			Slug::class => static fn () => new Slug(),
			Auditable::class => static fn (ContainerInterface $container) => new Auditable(
				$container->get(ActorId::class),
				$container->get(Clock::class),
			),
		];
		foreach ($factories as $class => $factory) {
			if (! $container->hasBinding($class)) {
				$container->shared($class, $factory);
			}
		}

		return $container;
	}
}
