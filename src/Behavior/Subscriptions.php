<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Operation\OperationHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\HookPointInterface;
use ReflectionClass;

/** @internal Only method names and points are shared across containers and operations. */
final class Subscriptions
{
	/** @var array<class-string, self> */
	private static array $cache = [];

	/** @var array<string, list<string>> */
	public readonly array $operations;

	/** @var list<array{HookPointInterface, string}> */
	public readonly array $writes;

	private function __construct(string $class)
	{
		$operations = $writes = [];
		foreach ((new ReflectionClass($class))->getMethods() as $method) {
			foreach ($method->getAttributes(On::class) as $attribute) {
				$name = $method->getName();
				if (! $method->isPublic() || $method->isStatic() || $method->getNumberOfParameters() !== 2) {
					throw new InvalidArgumentException("Hook {$class}::{$name} must be a public instance method with two parameters (subject and scope).");
				}
				$point = $attribute->newInstance()->point;
				if ($point instanceof OperationHook) {
					$operations[$point->name][] = $name;
				} else {
					$writes[] = [$point, $name];
				}
			}
		}
		$this->operations = $operations;
		$this->writes = $writes;
	}

	public static function for(string $class): self
	{
		return self::$cache[$class] ??= new self($class);
	}

	public static function assertCollection(string $class): void
	{
		foreach (self::for($class)->writes as [$point]) {
			if ($point === FlushHook::Before) {
				throw new InvalidArgumentException("{$class} uses FlushHook::Before, which runs before collections are known. Register it on the definitions or with forFlush().");
			}
		}
	}
}
