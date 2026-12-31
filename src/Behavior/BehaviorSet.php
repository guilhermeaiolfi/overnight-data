<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ReflectionClass;

/** Ordered registrations. Composition never resolves a service or alters another set. */
final class BehaviorSet
{
	/** @var array<class-string, array<string, mixed>> */
	private array $global = [];

	/** @var array<string, array<class-string, array<string, mixed>>> */
	private array $collections = [];

	/** @var array<class-string, true> */
	private array $composing = [];

	private function __construct()
	{
	}

	public static function empty(): self
	{
		return new self();
	}

	public static function from(self|BehaviorBundleInterface $bundle): self
	{
		return $bundle instanceof self ? $bundle : self::empty()->with($bundle);
	}

	/** @param array<string, mixed> $options */
	public function with(string|BehaviorBundleInterface $behavior, array $options = []): self
	{
		$next = clone $this;
		if ($behavior instanceof BehaviorBundleInterface) {
			if ($options !== []) {
				throw new InvalidArgumentException('Pass options to the bundle constructor.');
			}
			if (isset($this->composing[$behavior::class])) {
				throw new LogicException('Circular behavior bundle: ' . $behavior::class);
			}
			$next->composing[$behavior::class] = true;
			$result = clone $behavior->compose($next);
			$result->composing = $this->composing;

			return $result;
		}

		self::validate($behavior);
		$next->global[$behavior] = $options;

		return $next;
	}

	/** @param array<string, mixed> $options */
	public function forCollection(CollectionInterface|string $collection, string $behavior, array $options = []): self
	{
		if ($collection instanceof CollectionInterface) {
			$collection->assertBuilt(self::class);
			$collection = $collection->getName();
		}
		$name = trim($collection);
		if ($name === '') {
			throw new InvalidArgumentException('Collection name cannot be empty.');
		}
		self::validate($behavior);
		if (is_a($behavior, RegistryBehavior::class, true) || is_a($behavior, FlushBehaviorInterface::class, true)) {
			throw new InvalidArgumentException("Cannot restrict '{$behavior}' to one collection.");
		}
		$next = clone $this;
		$next->collections[$name][$behavior] = $options;

		return $next;
	}

	/** Remove a global registration. Compiled declarations are independent. */
	public function without(string $behavior): self
	{
		$next = clone $this;
		unset($next->global[$behavior]);

		return $next;
	}

	/**
	 * Replace a global registration in its original position.
	 * @param array<string, mixed> $options
	 */
	public function replace(string $existing, string $replacement, array $options = []): self
	{
		if (! isset($this->global[$existing])) {
			throw new InvalidArgumentException("Unknown behavior '{$existing}'.");
		}
		if ($existing !== $replacement && isset($this->global[$replacement])) {
			throw new InvalidArgumentException("Behavior '{$replacement}' is already registered.");
		}
		self::validate($replacement);
		$next = clone $this;
		$next->global = [];
		foreach ($this->global as $class => $values) {
			if ($class === $existing) {
				$next->global[$replacement] = $options;
			} else {
				$next->global[$class] = $values;
			}
		}

		return $next;
	}

	/**
	 * Expand an authoring bundle before the definition graph stores its metadata.
	 * @internal
	 * @return array<class-string<Behavior|RegistryBehavior>, array<string, mixed>>
	 */
	public function getDeclarations(array $options, bool $allowRegistry): array
	{
		if ($options !== [] || $this->collections !== []) {
			throw new InvalidArgumentException('Set options on each behavior and select collections on the definition.');
		}
		foreach ($this->global as $class => $_) {
			if (! is_a($class, Behavior::class, true) && ! ($allowRegistry && is_a($class, RegistryBehavior::class, true))) {
				throw new InvalidArgumentException("Behavior '{$class}' cannot be declared here.");
			}
		}

		return $this->global;
	}

	/** @return array<class-string, array<string, mixed>> */
	public function getRegistrations(): array
	{
		return $this->global;
	}

	/** @return array<string, array<class-string, array<string, mixed>>> */
	public function getCollections(): array
	{
		return $this->collections;
	}

	/** Additions must preserve existing options and relative ordering. */
	public function includes(self $other): bool
	{
		if (array_intersect_key($this->global, $other->global) !== $other->global) {
			return false;
		}
		foreach ($other->collections as $name => $entries) {
			if (array_intersect_key($this->collections[$name] ?? [], $entries) !== $entries) {
				return false;
			}
		}
		foreach ($this->collections as $name => $entries) {
			foreach (array_intersect_key($entries, $other->global) as $class => $options) {
				if ($options !== ($other->collections[$name][$class] ?? $other->global[$class])) {
					return false;
				}
			}
		}

		return true;
	}

	private static function validate(string $class): void
	{
		if ((! is_a($class, Behavior::class, true) && ! is_a($class, RegistryBehavior::class, true)
			&& ! is_a($class, WriteBehaviorInterface::class, true) && ! is_a($class, FlushBehaviorInterface::class, true))
			|| ! (new ReflectionClass($class))->isInstantiable()
		) {
			throw new InvalidArgumentException("Invalid behavior '{$class}'.");
		}
	}
}
