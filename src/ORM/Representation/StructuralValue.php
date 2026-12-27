<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use DateTime;
use DateTimeInterface;
use ReflectionClass;
use Throwable;
use UnitEnum;

/**
 * Structural snapshotting and equality for value baselines.
 *
 * Detects equal object replacements (different instance, same state) as unchanged
 * and in-place mutations of mutable value objects (same instance, changed state) as changed.
 *
 * @internal
 */
final class StructuralValue
{
	private function __construct()
	{
	}

	public static function snapshot(mixed $value): mixed
	{
		$seen = [];

		return self::capture($value, $seen);
	}

	/**
	 * Preserve an independent copy of a baseline value for lazy decomposition
	 * on unconfirmed adopted records without invoking user setters at attach time.
	 */
	public static function copyBaseline(mixed $value): mixed
	{
		if ($value === null || is_scalar($value) || $value instanceof UnitEnum) {
			return $value;
		}
		if ($value instanceof DateTimeInterface) {
			return $value instanceof DateTime ? clone $value : $value;
		}
		if (is_array($value)) {
			return array_map(self::copyBaseline(...), $value);
		}
		if (is_object($value)) {
			if ((new ReflectionClass($value))->isReadOnly()) {
				return $value;
			}

			try {
				return clone $value;
			} catch (Throwable) {
				return $value;
			}
		}

		return $value;
	}

	public static function equals(mixed $current, mixed $snapshot): bool
	{
		$seen = [];

		return self::compare($current, $snapshot, $seen);
	}

	/** @param array<int, int> $seen */
	private static function capture(mixed $value, array &$seen): mixed
	{
		if ($value === null || is_scalar($value) || $value instanceof UnitEnum) {
			return $value;
		}

		if ($value instanceof DateTimeInterface) {
			return $value instanceof DateTime ? clone $value : $value;
		}

		if (is_array($value)) {
			$out = [];
			foreach ($value as $k => $v) {
				$out[$k] = self::capture($v, $seen);
			}

			return $out;
		}

		if (is_object($value)) {
			$id = spl_object_id($value);
			if (isset($seen[$id])) {
				return new StructuralSnapshot("\0cycle", ['ref' => $seen[$id]]);
			}
			$seen[$id] = count($seen);
			$props = [];
			foreach ((array) $value as $k => $v) {
				$props[$k] = self::capture($v, $seen);
			}

			return new StructuralSnapshot($value::class, $props);
		}

		return $value;
	}

	/** @param array<int, int> $seen */
	private static function compare(mixed $current, mixed $snapshot, array &$seen): bool
	{
		if ($snapshot instanceof StructuralSnapshot) {
			if ($current instanceof StructuralSnapshot) {
				return $current->class === $snapshot->class
					&& self::compareArrays($current->properties, $snapshot->properties, $seen);
			}
			if (! is_object($current) || $current instanceof UnitEnum || $current instanceof DateTimeInterface) {
				return false;
			}
			$id = spl_object_id($current);
			if (isset($seen[$id])) {
				return $snapshot->class === "\0cycle" && ($snapshot->properties['ref'] ?? null) === $seen[$id];
			}
			if ($current::class !== $snapshot->class) {
				return false;
			}
			$seen[$id] = count($seen);

			return self::compareArrays((array) $current, $snapshot->properties, $seen);
		}

		if ($current instanceof StructuralSnapshot) {
			return self::compare($snapshot, $current, $seen);
		}

		if ($snapshot instanceof DateTimeInterface) {
			return $current instanceof DateTimeInterface
				&& $current::class === $snapshot::class
				&& $current == $snapshot;
		}

		if (is_array($snapshot)) {
			return is_array($current) && self::compareArrays($current, $snapshot, $seen);
		}

		return $current === $snapshot;
	}

	/**
	 * @param array<array-key, mixed> $left
	 * @param array<array-key, mixed> $right
	 * @param array<int, int> $seen
	 */
	private static function compareArrays(array $left, array $right, array &$seen): bool
	{
		if (count($left) !== count($right) || array_keys($left) !== array_keys($right)) {
			return false;
		}

		foreach ($right as $k => $expected) {
			if (! self::compare($left[$k], $expected, $seen)) {
				return false;
			}
		}

		return true;
	}
}
