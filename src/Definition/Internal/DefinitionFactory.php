<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Registry;
use ReflectionClass;

/**
 * Validates and instantiates object-owned definition nodes.
 *
 * @internal
 */
final class DefinitionFactory
{
	/** @var array<string, array<string, true>> */
	private static array $validatedClasses = [];

	/**
	 * @template T of object
	 *
	 * @param class-string<T> $class
	 * @param class-string<T> $expectedType
	 * @return T&DefinitionNode
	 */
	public static function create(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		string $class,
		string $expectedType,
		string $context,
	): DefinitionNode {
		self::assertClass($class, $expectedType, $context);

		/** @var class-string<T&DefinitionNode> $class */
		return $class::createNew($owner, $name);
	}

	/**
	 * @template T of object
	 *
	 * @param array<string, mixed> $state
	 * @param class-string<T> $expectedType
	 * @return T&DefinitionNode
	 */
	public static function restore(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		array $state,
		string $expectedType,
		string $context,
	): DefinitionNode {
		$class = self::requireStoredClass($state, $expectedType, $context);

		/** @var class-string<T&DefinitionNode> $class */
		return $class::fromState($owner, $name, $state);
	}

	/**
	 * @param array<string, mixed> $state
	 * @param class-string $expectedType
	 * @return class-string<DefinitionNode>
	 */
	public static function requireStoredClass(array $state, string $expectedType, string $context): string
	{
		$class = $state['class'] ?? null;
		if (! is_string($class) || $class === '') {
			throw new InvalidDefinitionClassException(sprintf('%s definition is missing required class discriminator.', ucfirst($context)));
		}

		self::assertClass($class, $expectedType, $context);

		/** @var class-string<DefinitionNode> $class */
		return $class;
	}

	/**
	 * @param class-string $expectedType
	 */
	private static function assertClass(string $class, string $expectedType, string $context): void
	{
		if (isset(self::$validatedClasses[$class][$expectedType])) {
			return;
		}

		if (! class_exists($class)) {
			throw new InvalidDefinitionClassException(sprintf('Unknown %s class "%s".', $context, $class));
		}

		if (! is_a($class, $expectedType, true)) {
			throw new InvalidDefinitionClassException(sprintf('Invalid %s class "%s".', $context, $class));
		}

		if (! is_a($class, DefinitionNode::class, true)) {
			throw new InvalidDefinitionClassException(
				sprintf('Stored %s class "%s" must extend %s.', $context, $class, DefinitionNode::class)
			);
		}

		$reflection = new ReflectionClass($class);
		$constructor = $reflection->getConstructor();
		if ($reflection->isAbstract() || ($constructor !== null && $constructor->isPrivate())) {
			throw new InvalidDefinitionClassException(sprintf('Invalid %s class "%s".', $context, $class));
		}

		self::$validatedClasses[$class][$expectedType] = true;
	}
}
