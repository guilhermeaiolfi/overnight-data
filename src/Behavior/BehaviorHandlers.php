<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Support\ServiceResolverInterface;
use ReflectionClass;

/**
 * One handler per class for the lifetime of a build or an operation.
 *
 * @internal
 */
final class BehaviorHandlers implements ServiceResolverInterface
{
	/** @var array<string, object> */
	private array $handlers = [];

	public function __construct(private readonly ServiceResolverInterface $services)
	{
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function resolve(string $id): object
	{
		$handler = $this->handlers[$id] ?? $this->services->resolve($id);
		if (! $handler instanceof $id) {
			throw new InvalidArgumentException(sprintf("Expected a '%s' handler, got '%s'.", $id, $handler::class));
		}

		return $this->handlers[$id] = $handler;
	}

	/**
	 * Validate plain registrations from metadata before resolving any service.
	 *
	 * @template T of Behavior|RegistryBehavior
	 * @param class-string<T> $base
	 * @return array<class-string<T>, array<string, mixed>>
	 */
	public static function registrations(mixed $raw, string $base): array
	{
		if (! is_array($raw)) {
			throw new InvalidArgumentException("Expected an array of {$base} registrations.");
		}
		foreach ($raw as $class => $options) {
			if (! is_string($class) || ! is_a($class, $base, true) || (new ReflectionClass($class))->isAbstract()) {
				throw new InvalidArgumentException("Invalid {$base} class '{$class}'.");
			}
			if (! is_array($options)) {
				throw new InvalidArgumentException("Options for behavior '{$class}' must be an array.");
			}
		}

		return $raw;
	}
}
