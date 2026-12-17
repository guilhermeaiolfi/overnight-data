<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\DisplayInterface;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Interface\InterfaceInterface;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Support\DefinitionNode;
use ReflectionClass;

/**
 * @internal Creates and restores object-owned definition nodes.
 */
final class DefinitionFactory
{
	/**
	 * @template T of DisplayInterface
	 * @param class-string<T> $class
	 * @return T
	 */
	public static function createAuthoringDisplay(DefinitionNode $owner, string $name, string $class): DisplayInterface
	{
		/** @var T $display */
		$display = self::createAuthoring($owner, $name, $class, DisplayInterface::class, 'display');

		return $display;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function restoreAuthoringDisplay(DefinitionNode $owner, string $name, array $state): DisplayInterface
	{
		/** @var DisplayInterface $display */
		$display = self::restoreAuthoring($owner, $name, $state, DisplayInterface::class, 'display');

		return $display;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function restoreRuntimeDisplay(DefinitionNode $owner, string $name, array $state): DisplayInterface
	{
		/** @var DisplayInterface $display */
		$display = self::restoreRuntime($owner, $name, $state, DisplayInterface::class, 'display');

		return $display;
	}

	/**
	 * @template T of InterfaceInterface
	 * @param class-string<T> $class
	 * @return T
	 */
	public static function createAuthoringInterface(DefinitionNode $owner, string $name, string $class): InterfaceInterface
	{
		/** @var T $interface */
		$interface = self::createAuthoring($owner, $name, $class, InterfaceInterface::class, 'interface');

		return $interface;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function restoreAuthoringInterface(DefinitionNode $owner, string $name, array $state): InterfaceInterface
	{
		/** @var InterfaceInterface $interface */
		$interface = self::restoreAuthoring($owner, $name, $state, InterfaceInterface::class, 'interface');

		return $interface;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function restoreRuntimeInterface(DefinitionNode $owner, string $name, array $state): InterfaceInterface
	{
		/** @var InterfaceInterface $interface */
		$interface = self::restoreRuntime($owner, $name, $state, InterfaceInterface::class, 'interface');

		return $interface;
	}

	/**
	 * Create a mutable authoring node.
	 *
	 * @template T of object
	 *
	 * @param class-string<T> $class
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	public static function createAuthoring(
		Definitions|DefinitionNode $owner,
		string $name,
		string $class,
		string $expectedType,
		string $context,
	): object {
		self::assertAuthoringClass($class, $expectedType, $context);

		/** @var T&DefinitionNode $node */
		$node = $class::createNew($owner, $name);

		return $node;
	}

	/**
	 * Restore a mutable authoring node from exported state.
	 *
	 * @template T of object
	 *
	 * @param array<string, mixed> $state
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	public static function restoreAuthoring(
		Definitions|DefinitionNode $owner,
		string $name,
		array $state,
		string $expectedType,
		string $context,
	): object {
		$class = self::requireStoredAuthoringClass($state, $expectedType, $context);

		/** @var T&DefinitionNode $node */
		$node = $class::fromState($owner, $name, $state);

		return $node;
	}

	/**
	 * Restore a read-only runtime node from exported state, rejecting mutable authoring classes.
	 *
	 * @template T of object
	 *
	 * @param array<string, mixed> $state
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	public static function restoreRuntime(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		array $state,
		string $expectedType,
		string $context,
	): object {
		$class = self::requireStoredRuntimeClass($state, $expectedType, $context);

		/** @var T&DefinitionNode $node */
		$node = $class::fromState($owner, $name, $state);

		return $node;
	}

	/**
	 * Restore either an authoring or read-only node (used for authoring plugin slots that may hold
	 * read-only one-value plugins alongside mutable plugins).
	 *
	 * @template T of object
	 *
	 * @param array<string, mixed> $state
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	public static function restore(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		array $state,
		string $expectedType,
		string $context,
	): object {
		$class = self::requireStoredClass($state, $expectedType, $context);

		/** @var T&DefinitionNode $node */
		$node = $class::fromState($owner, $name, $state);

		return $node;
	}

	/**
	 * @param array<string, mixed> $state
	 * @param class-string $expectedType
	 * @return class-string
	 */
	public static function requireStoredAuthoringClass(array $state, string $expectedType, string $context): string
	{
		$class = self::extractDiscriminator($state, $context);
		self::assertAuthoringClass($class, $expectedType, $context);

		return $class;
	}

	/**
	 * @param array<string, mixed> $state
	 * @param class-string $expectedType
	 * @return class-string
	 */
	public static function requireStoredRuntimeClass(array $state, string $expectedType, string $context): string
	{
		$class = self::extractDiscriminator($state, $context);
		self::assertRuntimeClass($class, $expectedType, $context);

		return $class;
	}

	/**
	 * @param array<string, mixed> $state
	 * @param class-string $expectedType
	 * @return class-string
	 */
	public static function requireStoredClass(array $state, string $expectedType, string $context): string
	{
		$class = self::extractDiscriminator($state, $context);
		self::assertClass($class, $expectedType, $context);

		return $class;
	}

	/**
	 * @param class-string $expectedType
	 */
	public static function assertAuthoringClass(string $class, string $expectedType, string $context): void
	{
		self::assertClass($class, $expectedType, $context);

		if (! is_a($class, MutableDefinitionInterface::class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'%s authoring class "%s" is read-only and must implement %s. Use a mutable authoring subclass or configure ->runtimeClass(%s::class).',
				ucfirst($context),
				$class,
				MutableDefinitionInterface::class,
				$class,
			));
		}
	}

	/**
	 * @param class-string $expectedType
	 */
	public static function assertRuntimeClass(string $class, string $expectedType, string $context): void
	{
		self::assertClass($class, $expectedType, $context);

		if (is_a($class, MutableDefinitionInterface::class, true)) {
			throw new InvalidDefinitionClassException(sprintf(
				'Runtime %s class "%s" cannot implement %s; built registries may only hydrate read-only runtime definitions.',
				$context,
				$class,
				MutableDefinitionInterface::class,
			));
		}
	}

	/**
	 * @param class-string $expectedType
	 */
	public static function assertClass(string $class, string $expectedType, string $context): void
	{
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

		if ((new ReflectionClass($class))->isAbstract()) {
			throw new InvalidDefinitionClassException(sprintf('Concrete %s class expected, abstract class "%s" given.', $context, $class));
		}
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private static function extractDiscriminator(array $state, string $context): string
	{
		$class = $state['class'] ?? null;
		if (! is_string($class) || $class === '') {
			throw new InvalidDefinitionClassException(sprintf('%s definition is missing required class discriminator.', ucfirst($context)));
		}

		return $class;
	}
}
