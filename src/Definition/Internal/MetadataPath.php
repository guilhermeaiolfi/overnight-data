<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

/**
 * Pure array helpers for dot-path metadata lookup and updates with literal-key precedence.
 *
 * @internal
 */
final class MetadataPath
{
	/**
	 * @param array<string, mixed> $items
	 */
	public static function get(array $items, string $key, mixed $default = null): mixed
	{
		if (array_key_exists($key, $items)) {
			return $items[$key];
		}

		if (! str_contains($key, '.')) {
			return $default;
		}

		$current = $items;
		foreach (explode('.', $key) as $segment) {
			if (! is_array($current) || ! array_key_exists($segment, $current)) {
				return $default;
			}

			$current = $current[$segment];
		}

		return $current;
	}

	/**
	 * @param array<string, mixed> $items
	 */
	public static function has(array $items, string $key): bool
	{
		if ($items === []) {
			return false;
		}

		if (array_key_exists($key, $items)) {
			return true;
		}

		if (! str_contains($key, '.')) {
			return false;
		}

		$current = $items;
		foreach (explode('.', $key) as $segment) {
			if (! is_array($current) || ! array_key_exists($segment, $current)) {
				return false;
			}

			$current = $current[$segment];
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $items
	 * @return array<string, mixed>
	 */
	public static function set(array $items, string $key, mixed $sanitizedValue): array
	{
		if (array_key_exists($key, $items) || ! str_contains($key, '.')) {
			$items[$key] = $sanitizedValue;

			return $items;
		}

		/** @var array<string, mixed> $updated */
		$updated = self::setSegment($items, explode('.', $key), 0, $sanitizedValue);

		return $updated;
	}

	/**
	 * @param array<string, mixed> $items
	 * @return array<string, mixed>
	 */
	public static function remove(array $items, string $key): array
	{
		if (array_key_exists($key, $items)) {
			unset($items[$key]);

			return $items;
		}

		if (! str_contains($key, '.')) {
			return $items;
		}

		/** @var array<string, mixed> $updated */
		$updated = self::removeSegment($items, explode('.', $key), 0);

		return $updated;
	}

	/**
	 * @param array<array-key, mixed> $items
	 * @param list<string> $segments
	 * @return array<array-key, mixed>
	 */
	private static function setSegment(array $items, array $segments, int $index, mixed $value): array
	{
		$segment = $segments[$index];
		if ($index === count($segments) - 1) {
			$items[$segment] = $value;

			return $items;
		}

		$next = isset($items[$segment]) && is_array($items[$segment]) ? $items[$segment] : [];
		$items[$segment] = self::setSegment($next, $segments, $index + 1, $value);

		return $items;
	}

	/**
	 * @param array<array-key, mixed> $items
	 * @param list<string> $segments
	 * @return array<array-key, mixed>
	 */
	private static function removeSegment(array $items, array $segments, int $index): array
	{
		$segment = $segments[$index];
		if (! array_key_exists($segment, $items)) {
			return $items;
		}

		if ($index === count($segments) - 1) {
			unset($items[$segment]);

			return $items;
		}

		if (! is_array($items[$segment])) {
			return $items;
		}

		$items[$segment] = self::removeSegment($items[$segment], $segments, $index + 1);

		return $items;
	}
}
