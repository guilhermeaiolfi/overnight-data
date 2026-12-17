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
final class BehaviorHandlers
{
	/** @var array<string, Behavior|RegistryBehavior> */
	private array $handlers = [];

	public function __construct(private readonly ServiceResolverInterface $services)
	{
	}

	/**
	 * @template T of Behavior|RegistryBehavior
	 * @param class-string<T> $class
	 * @return T
	 */
	public function get(string $class): Behavior|RegistryBehavior
	{
		$handler = $this->handlers[$class] ?? $this->services->resolve($class);
		if (! $handler instanceof $class) {
			throw new InvalidArgumentException(sprintf("Expected a '%s' handler, got '%s'.", $class, $handler::class));
		}

		return $this->handlers[$class] = $handler;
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
