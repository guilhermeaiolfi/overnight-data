<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\DisplayInterface;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Interface\InterfaceInterface;
use ON\Data\Definition\Registry;
use ON\Data\Support\DefinitionNode;

/**
 * @internal Creates and restores object-owned definition nodes.
 */
final class DefinitionFactory
{
	/**
	 * @param class-string<DisplayInterface> $class
	 */
	public static function createDisplay(DefinitionNode $owner, string $name, string $class): DisplayInterface
	{
		/** @var DisplayInterface $display */
		$display = self::create($owner, $name, $class, DisplayInterface::class, 'display');

		return $display;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function restoreDisplay(DefinitionNode $owner, string $name, array $state): DisplayInterface
	{
		/** @var DisplayInterface $display */
		$display = self::restore($owner, $name, $state, DisplayInterface::class, 'display');

		return $display;
	}

	/**
	 * @param class-string<InterfaceInterface> $class
	 */
	public static function createInterface(DefinitionNode $owner, string $name, string $class): InterfaceInterface
	{
		/** @var InterfaceInterface $interface */
		$interface = self::create($owner, $name, $class, InterfaceInterface::class, 'interface');

		return $interface;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function restoreInterface(DefinitionNode $owner, string $name, array $state): InterfaceInterface
	{
		/** @var InterfaceInterface $interface */
		$interface = self::restore($owner, $name, $state, InterfaceInterface::class, 'interface');

		return $interface;
	}

	/**
	 * @template T of object
	 *
	 * @param class-string<T> $class
	 * @param class-string<T> $expectedType
	 * @return T
	 */
	public static function create(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		string $class,
		string $expectedType,
		string $context,
	): object {
		self::assertClass($class, $expectedType, $context);

		/** @var T&DefinitionNode $node */
		$node = $class::createNew($owner, $name);

		return $node;
	}

	/**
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
	public static function requireStoredClass(array $state, string $expectedType, string $context): string
	{
		$class = $state['class'] ?? null;
		if (! is_string($class) || $class === '') {
			throw new InvalidDefinitionClassException(sprintf('%s definition is missing required class discriminator.', ucfirst($context)));
		}

		self::assertClass($class, $expectedType, $context);

		return $class;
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
	}
}
