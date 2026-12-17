<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Definitions;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;

/**
 * Standalone service wiring for the built-in {@see Behavior} implementations.
 *
 * Registers explicit, magic-free factories on {@see SimpleServiceResolver} using
 * {@see Clock}, {@see ActorId}, {@see TenantResolverInterface}, and a lazy
 * {@see DataRuntimeProvider}, while preserving explicit user overrides and keeping
 * {@see Definitions::build()} completely offline.
 */
final class BuiltinBehaviors
{
	/**
	 * Create a standalone {@see SimpleServiceResolver} pre-wired for the built-in behaviors.
	 *
	 * Pass a Closure for `$runtime` (or omit it during offline definition builds) to avoid
	 * opening database connections until a runtime behavior actually needs the runtime.
	 *
	 * @param DataRuntimeProvider|DataRuntime|(Closure(): DataRuntime)|null $runtime
	 * @param array<string, object|Closure> $services Additional or overriding service bindings.
	 */
	public static function resolver(
		DataRuntimeProvider|DataRuntime|Closure|null $runtime = null,
		?TenantResolverInterface $tenants = null,
		?Clock $clock = null,
		?ActorId $actors = null,
		array $services = [],
	): SimpleServiceResolver {
		$resolver = new SimpleServiceResolver($services);

		return self::register(
			$resolver,
			runtime: $runtime,
			tenants: $tenants,
			clock: $clock,
			actors: $actors,
		);
	}

	/**
	 * Register built-in behavior factories on an existing {@see SimpleServiceResolver}
	 * without overwriting explicit behavior registrations already present on the resolver.
	 *
	 * @param DataRuntimeProvider|DataRuntime|(Closure(): DataRuntime)|null $runtime
	 */
	public static function register(
		SimpleServiceResolver $services,
		DataRuntimeProvider|DataRuntime|Closure|null $runtime = null,
		?TenantResolverInterface $tenants = null,
		?Clock $clock = null,
		?ActorId $actors = null,
	): SimpleServiceResolver {
		if ($clock !== null) {
			$services->instance(Clock::class, $clock);
		}
		if ($actors !== null) {
			$services->instance(ActorId::class, $actors);
		}
		if ($tenants !== null) {
			$services->instance(TenantResolverInterface::class, $tenants);
		}
		if ($runtime !== null) {
			$provider = $runtime instanceof DataRuntimeProvider ? $runtime : new DataRuntimeProvider($runtime);
			$services->instance(DataRuntimeProvider::class, $provider);
		}

		if (! $services->has(Timestamps::class)) {
			$services->factory(
				Timestamps::class,
				static fn (ServiceResolverInterface $resolver): Timestamps => new Timestamps(
					$resolver->resolve(Clock::class),
				),
			);
		}

		if (! $services->has(Blameable::class)) {
			$services->factory(
				Blameable::class,
				static fn (ServiceResolverInterface $resolver): Blameable => new Blameable(
					$resolver->resolve(ActorId::class),
				),
			);
		}

		if (! $services->has(SoftDeletes::class)) {
			$services->factory(
				SoftDeletes::class,
				static fn (ServiceResolverInterface $resolver): SoftDeletes => new SoftDeletes(
					$resolver->resolve(Clock::class),
				),
			);
		}

		if (! $services->has(TenantScoped::class)) {
			$services->factory(
				TenantScoped::class,
				static fn (ServiceResolverInterface $resolver): TenantScoped => new TenantScoped(
					self::resolveTenantResolver($resolver),
					self::resolveRuntimeProvider($resolver),
				),
			);
		}

		if (! $services->has(Slug::class)) {
			$services->factory(
				Slug::class,
				static fn (ServiceResolverInterface $resolver): Slug => new Slug(
					self::resolveRuntimeProvider($resolver),
				),
			);
		}

		if (! $services->has(Auditable::class)) {
			$services->factory(
				Auditable::class,
				static fn (ServiceResolverInterface $resolver): Auditable => new Auditable(
					self::resolveRuntimeProvider($resolver),
					$resolver->resolve(ActorId::class),
					$resolver->resolve(Clock::class),
				),
			);
		}

		return $services;
	}

	private static function resolveTenantResolver(ServiceResolverInterface $resolver): TenantResolverInterface
	{
		if ($resolver->has(TenantResolverInterface::class)) {
			return $resolver->resolve(TenantResolverInterface::class);
		}

		return new class ($resolver) implements TenantResolverInterface {
			public function __construct(private readonly ServiceResolverInterface $resolver)
			{
			}

			public function resolve(mixed $user): int|string|null
			{
				if ($this->resolver->has(TenantResolverInterface::class)) {
					return $this->resolver->resolve(TenantResolverInterface::class)->resolve($user);
				}

				throw new LogicException(
					'TenantScoped requires a TenantResolverInterface at runtime. Register one via BuiltinBehaviors::resolver(tenants: ...) or SimpleServiceResolver::instance(TenantResolverInterface::class, ...).'
				);
			}
		};
	}

	private static function resolveRuntimeProvider(ServiceResolverInterface $resolver): DataRuntimeProvider
	{
		if ($resolver->has(DataRuntimeProvider::class)) {
			return $resolver->resolve(DataRuntimeProvider::class);
		}

		return new DataRuntimeProvider(static function () use ($resolver): DataRuntime {
			if ($resolver->has(DataRuntimeProvider::class)) {
				return $resolver->resolve(DataRuntimeProvider::class)->get();
			}
			if ($resolver->has(DataRuntime::class)) {
				return $resolver->resolve(DataRuntime::class);
			}

			throw new LogicException(
				'A DataRuntimeProvider is required at runtime by Slug, TenantScoped, or Auditable. Register one via BuiltinBehaviors::resolver(runtime: ...) or SimpleServiceResolver::instance(DataRuntimeProvider::class, ...).'
			);
		});
	}
}
