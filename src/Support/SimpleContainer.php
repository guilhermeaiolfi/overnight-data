<?php

declare(strict_types=1);

namespace ON\Data\Support;

use Closure;
use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;

/**
 * Default standalone {@see ContainerInterface} supporting explicit instances,
 * lazy shared or transient factories, and dependency-free constructors without magic autowiring.
 */
final class SimpleContainer implements ContainerInterface
{
	/** @var array<string, object> */
	private array $bindings = [];

	/** @var array<string, object|null> Shared factories, reset when the container is reconfigured. */
	private array $shared = [];

	/** @var array<string, true> */
	private array $resolving = [];

	/**
	 * @param array<string, object|Closure> $bindings Explicit instances or transient factories keyed by class/interface name.
	 */
	public function __construct(array $bindings = [])
	{
		foreach ($bindings as $id => $entry) {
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

		$this->configure($id, $instance);

		return $this;
	}

	/** Resolve on first use and share the successful result. */
	public function shared(string $id, Closure $factory): self
	{
		$this->factory($id, $factory);
		$this->shared[$id] = null;

		return $this;
	}

	private function configure(string $id, object $binding): void
	{
		$this->bindings[$id] = $binding;
		unset($this->shared[$id]);
		// A replacement can affect dependencies of any lazily constructed service.
		$this->shared = array_fill_keys(array_keys($this->shared), null);
	}

	public function hasBinding(string $id): bool
	{
		return isset($this->bindings[$id]);
	}

	/**
	 * Register a transient factory invoked on each {@see get()} call.
	 *
	 * The factory receives this container as its first argument.
	 */
	public function factory(string $id, Closure $factory): self
	{
		$this->assertValidId($id);

		$this->configure($id, $factory);

		return $this;
	}

	public function has(string $id): bool
	{
		if ($this->hasBinding($id)) {
			return true;
		}

		if (! class_exists($id)) {
			return false;
		}

		$class = new ReflectionClass($id);

		return $class->isInstantiable() && ($class->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0;
	}

	/**
	 * @template T of object
	 * @param string|class-string<T> $id
	 * @return ($id is class-string<T> ? T : object)
	 */
	public function get(string $id): object
	{
		if (isset($this->shared[$id])) {
			return $this->shared[$id];
		}
		$entry = $this->bindings[$id] ?? null;
		if ($entry === null) {
			if (! class_exists($id)) {
				throw new ServiceNotFoundException("Service '{$id}' is not registered.");
			}
			$class = new ReflectionClass($id);
			if (! $class->isInstantiable()) {
				throw new ServiceNotFoundException("Service '{$id}' is not instantiable.");
			}
			if ($class->getConstructor()?->getNumberOfRequiredParameters() > 0) {
				throw new ServiceNotFoundException("Service '{$id}' needs a binding. Without one its constructor must not require arguments.");
			}

			return $class->newInstance();
		}

		if (! $entry instanceof Closure) {
			return $entry;
		}

		if (isset($this->resolving[$id])) {
			throw new ContainerException(sprintf("Circular service factory resolution detected for '%s'.", $id));
		}

		$this->resolving[$id] = true;

		try {
			$resolved = $entry($this);
		} catch (NotFoundExceptionInterface $error) {
			throw new ContainerException("Cannot create '{$id}'. " . $error->getMessage(), previous: $error);
		} finally {
			unset($this->resolving[$id]);
		}

		if (! is_object($resolved) || ((class_exists($id) || interface_exists($id)) && ! $resolved instanceof $id)) {
			throw new ContainerException(sprintf(
				"Service factory for '%s' returned an invalid entry of type %s.",
				$id,
				get_debug_type($resolved),
			));
		}

		if (array_key_exists($id, $this->shared)) {
			$this->shared[$id] = $resolved;
		}

		return $resolved;
	}

	private function assertValidId(string $id): void
	{
		if (trim($id) === '') {
			throw new InvalidArgumentException('Service identifier must be a non-empty string.');
		}
	}
}
