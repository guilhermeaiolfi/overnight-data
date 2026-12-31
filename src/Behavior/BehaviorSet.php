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

	/** @var array<class-string, array<string, mixed>> */
	private array $flush = [];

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

		self::validateCollection($behavior, $this->flush);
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
		self::validateCollection($behavior, $this->flush);
		$next = clone $this;
		$next->collections[$name][$behavior] = $options;

		return $next;
	}

	/**
	 * Install one session-wide subscription per attempt, even without a registry.
	 * @param class-string<Behavior> $behavior
	 * @param array<string, mixed> $options
	 */
	public function forFlush(string $behavior, array $options = []): self
	{
		self::validate($behavior);
		foreach ([$this->global, ...$this->collections] as $entries) {
			if (isset($entries[$behavior])) {
				throw new InvalidArgumentException("Cannot register '{$behavior}' both session-wide and per collection.");
			}
		}
		$next = clone $this;
		$next->flush[$behavior] = $options;

		return $next;
	}

	/** @return array<class-string, array<string, mixed>> */
	public function getFlushRegistrations(): array
	{
		return $this->flush;
	}

	/** Remove a global registration. Compiled declarations are independent. */
	public function without(string $behavior): self
	{
		$next = clone $this;
		unset($next->global[$behavior], $next->flush[$behavior]);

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
		self::validateCollection($replacement, $this->flush);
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
	 * @return array<class-string<Behavior>, array<string, mixed>>
	 */
	public function getDeclarations(array $options, bool $registry = false): array
	{
		if (! $registry && $this->flush !== []) {
			throw new InvalidArgumentException('Declare flush subscriptions on the definitions without collection filters.');
		}
		if ($options !== [] || $this->collections !== []) {
			throw new InvalidArgumentException('Set options on each behavior and select collections on the definition.');
		}

		return $this->global + $this->flush;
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
		if (array_intersect_key($this->flush, $other->flush) !== $other->flush || array_intersect_key($this->global, $other->global) !== $other->global) {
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

	/** @return array<class-string<Behavior>, array<string, mixed>> */
	public static function registrations(mixed $raw): array
	{
		if (! is_array($raw)) {
			throw new InvalidArgumentException('Expected an array of behavior registrations.');
		}
		foreach ($raw as $class => $options) {
			if (! is_string($class) || ! is_array($options)) {
				throw new InvalidArgumentException('Invalid behavior registration.');
			}
			self::validate($class);
		}

		return $raw;
	}

	/** @internal */
	public static function validate(string $class): void
	{
		static $valid = [];
		if (isset($valid[$class])) {
			return;
		}
		if (! is_a($class, Behavior::class, true) || ! (new ReflectionClass($class))->isInstantiable()) {
			throw new InvalidArgumentException("Invalid behavior '{$class}'.");
		}
		Subscriptions::for($class);
		$valid[$class] = true;
	}

	/** @internal */
	public static function validateCollection(string $class, array $session = []): void
	{
		self::validate($class);
		Subscriptions::assertCollection($class);
		if (isset($session[$class])) {
			throw new InvalidArgumentException("Cannot register '{$class}' both session-wide and per collection.");
		}
	}
}
