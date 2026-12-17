<?php

declare(strict_types=1);

namespace ON\Data\Support;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;

/**
 * Default standalone {@see ServiceResolverInterface} supporting explicit instances,
 * transient factories, and dependency-free constructors without magic autowiring.
 */
final class SimpleServiceResolver implements ServiceResolverInterface
{
	/** @var array<string, object> */
	private array $instances = [];

	/** @var array<string, Closure> */
	private array $factories = [];

	/** @var array<string, true> */
	private array $resolving = [];

	/**
	 * @param array<string, object|Closure> $services Explicit instances or transient factories keyed by class/interface name.
	 */
	public function __construct(array $services = [])
	{
		foreach ($services as $id => $entry) {
			if (! is_string($id) || trim($id) === '') {
				throw new InvalidArgumentException('Service identifier must be a non-empty string.');
			}

			if ($entry instanceof Closure) {
				$this->factory($id, $entry);

				continue;
			}

			if (! is_object($entry)) {
				throw new InvalidArgumentException(sprintf(
					"Service registration for '%s' must be an object instance or Closure factory, %s given.",
					$id,
					get_debug_type($entry),
				));
			}

			$this->instance($id, $entry);
		}
	}

	/**
	 * Register an explicit shared service instance.
	 */
	public function instance(string $id, object $instance): self
	{
		$this->assertValidId($id);

		if ($instance instanceof Closure) {
			throw new InvalidArgumentException(sprintf(
				"Cannot register a Closure as a service instance for '%s'; use factory() instead.",
				$id,
			));
		}

		if ((class_exists($id) || interface_exists($id)) && ! $instance instanceof $id) {
			throw new InvalidArgumentException(sprintf(
				"Service instance for '%s' must be an instance of %s, %s given.",
				$id,
				$id,
				$instance::class,
			));
		}

		unset($this->factories[$id]);
		$this->instances[$id] = $instance;

		return $this;
	}

	/**
	 * Register a transient factory invoked on each {@see resolve()} call.
	 *
	 * The factory receives this resolver as its first argument.
	 */
	public function factory(string $id, Closure $factory): self
	{
		$this->assertValidId($id);

		unset($this->instances[$id]);
		$this->factories[$id] = $factory;

		return $this;
	}

	public function has(string $id): bool
	{
		if (isset($this->instances[$id]) || isset($this->factories[$id])) {
			return true;
		}

		if (! class_exists($id)) {
			return false;
		}

		$reflection = new ReflectionClass($id);
		if (! $reflection->isInstantiable()) {
			return false;
		}

		$constructor = $reflection->getConstructor();

		return $constructor === null || $constructor->getNumberOfRequiredParameters() === 0;
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function resolve(string $id): object
	{
		$this->assertValidId($id);

		if (isset($this->instances[$id])) {
			/** @var T $instance */
			$instance = $this->instances[$id];

			return $instance;
		}

		if (isset($this->factories[$id])) {
			if (isset($this->resolving[$id])) {
				throw new RuntimeException(sprintf("Circular service factory resolution detected for '%s'.", $id));
			}

			$this->resolving[$id] = true;

			try {
				$resolved = ($this->factories[$id])($this);
			} finally {
				unset($this->resolving[$id]);
			}

			if (! is_object($resolved)) {
				throw new RuntimeException(sprintf(
					"Service factory for '%s' must return an object, %s returned.",
					$id,
					get_debug_type($resolved),
				));
			}

			if ((class_exists($id) || interface_exists($id)) && ! $resolved instanceof $id) {
				throw new RuntimeException(sprintf(
					"Service factory for '%s' must return an instance of %s, %s returned.",
					$id,
					$id,
					$resolved::class,
				));
			}

			/** @var T $resolved */
			return $resolved;
		}

		if (! class_exists($id)) {
			throw new RuntimeException(sprintf("Service '%s' is not registered and does not name a loadable class.", $id));
		}

		$reflection = new ReflectionClass($id);
		if (! $reflection->isInstantiable()) {
			throw new RuntimeException(sprintf("Service '%s' is not instantiable and has no explicit registration.", $id));
		}

		$constructor = $reflection->getConstructor();
		if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
			throw new RuntimeException(sprintf(
				"Service '%s' requires constructor arguments and must be registered via instance() or factory().",
				$id,
			));
		}

		/** @var T $created */
		$created = $reflection->newInstance();

		return $created;
	}

	private function assertValidId(string $id): void
	{
		if (trim($id) === '') {
			throw new InvalidArgumentException('Service identifier must be a non-empty string.');
		}
	}
}
