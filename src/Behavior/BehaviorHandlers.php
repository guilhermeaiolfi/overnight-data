<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * One handler per class for the lifetime of a read or flush.
 *
 * @internal
 */
final class BehaviorHandlers
{
	/** @var array<string, object> */
	private array $handlers = [];

	public function __construct(private readonly ContainerInterface $container)
	{
	}

	/**
	 * @template T of object
	 * @param class-string<T> $id
	 * @return T
	 */
	public function resolve(string $id): object
	{
		$handler = $this->handlers[$id] ?? $this->container->get($id);
		if (! $handler instanceof $id) {
			throw new InvalidArgumentException(sprintf("Expected a '%s' handler, got '%s'.", $id, get_debug_type($handler)));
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
