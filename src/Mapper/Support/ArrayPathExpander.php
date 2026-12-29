<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Support;

use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingNode;
use ReflectionReference;

final class ArrayPathExpander
{
	/** @param list<array-key> $keys Source keys in the desired output order. */
	public static function compile(array $keys): CompiledArrayPaths
	{
		$paths = [];
		foreach ($keys as $key) {
			if (! is_int($key) && ! is_string($key)) {
				throw new MappingException('Expected a string or integer array key.');
			}
			$paths[$key] = is_string($key) && str_contains($key, '.') ? self::parseSegments($key) : [$key];
		}

		return new CompiledArrayPaths($paths);
	}

	/**
	 * @internal Split only the next step. A directly supplied value replaces the
	 * target, even if other keys contribute to that value.
	 * @param list<string>|null $expand
	 * @return array{array, array<array-key, true>}
	 */
	public static function partition(array $source, ?array $expand = null): array
	{
		$paths = [];
		foreach ($expand ?? array_keys($source) as $key) {
			if (is_string($key) && str_contains($key, '.') && array_key_exists($key, $source)) {
				$paths[$key] = self::parseSegments($key);
			}
		}
		if ($paths === []) {
			return [$source, []];
		}

		$values = $traverse = [];
		foreach ($source as $key => $value) {
			if (! isset($paths[$key])) {
				self::assignPath($values, [$key], $value);

				continue;
			}
			$segments = $paths[$key];
			$name = $segments[0];
			if (array_key_exists($name, $source)) {
				self::assignPath($values, $segments, $value);
			} else {
				$traverse[$name] = true;
				$values[$name][substr($key, strlen($name) + 1)] = $value;
			}
		}

		return [$values, $traverse];
	}

	/**
	 * @internal Expand result column paths without touching nested payloads.
	 * @param iterable<int, array<string, mixed>> $rows
	 * @return iterable<int, array<string, mixed>>
	 */
	public static function expandRows(iterable $rows): iterable
	{
		$keys = $plan = null;
		foreach ($rows as $index => $row) {
			$rowKeys = array_keys($row);
			if ($keys !== $rowKeys) {
				$keys = $rowKeys;
				$plan = null;
				foreach ($keys as $key) {
					if (is_string($key) && str_contains($key, '.')) {
						$plan = self::compile($keys);

						break;
					}
				}
			}
			yield $index => $plan?->expand($row) ?? $row;
		}
	}

	/**
	 * @param array<mixed> $source
	 *
	 * @return array<mixed>
	 */
	public static function expand(array $source): array
	{
		return self::compile(array_keys($source))->expand($source);
	}

	/**
	 * @param array<mixed> $target
	 * @internal Shared merge and reference handling for pre-parsed paths.
	 * @param non-empty-list<array-key> $segments
	 */
	public static function assignPath(array &$target, array $segments, mixed $value): void
	{
		$current = &$target;
		$currentPath = '';
		$lastIndex = count($segments) - 1;

		foreach ($segments as $index => $segment) {
			$currentPath = $currentPath === '' ? (string) $segment : $currentPath . '.' . $segment;
			$isLeaf = $index === $lastIndex;

			if ($isLeaf) {
				if (! array_key_exists($segment, $current)) {
					$current[$segment] = $value;

					return;
				}

				$existing = $current[$segment];
				if (is_array($existing) && is_array($value)) {
					self::detachReference($current, $segment);
					$current[$segment] = self::mergeBranches($existing, $value, $currentPath);

					return;
				}

				throw new MappingException(sprintf("Conflicting dotted-key path '%s'.", $currentPath));
			}

			if (! array_key_exists($segment, $current)) {
				$current[$segment] = [];
			}

			if (! is_array($current[$segment])) {
				throw new MappingException(sprintf("Conflicting dotted-key path '%s'.", $currentPath));
			}

			self::detachReference($current, $segment);
			$current = &$current[$segment];
		}
	}

	/** @param array<mixed> $branch */
	private static function detachReference(array &$branch, string|int $key): void
	{
		// Reflection requires the actual array key type, including integer list indexes.
		$index = (string) (int) $key === $key ? (int) $key : $key;
		if (ReflectionReference::fromArrayElement($branch, $index) !== null) {
			// Detach the entry before writing through it so expansion cannot modify the source.
			$branch = array_replace($branch, [$key => $branch[$key]]);
		}
	}

	/**
	 * @param array<mixed> $left
	 * @param array<mixed> $right
	 *
	 * @return array<mixed>
	 */
	private static function mergeBranches(array $left, array $right, string $path, int $depth = 0): array
	{
		if ($depth > MappingNode::MAX_DEPTH) {
			throw new MappingException(sprintf(
				"Maximum dotted-key merge depth of %d exceeded at path '%s'. The source may contain a recursive array reference.",
				MappingNode::MAX_DEPTH,
				$path,
			));
		}

		$replacements = [];
		foreach ($right as $key => $value) {
			if (! array_key_exists($key, $left)) {
				$replacements[$key] = $value;

				continue;
			}

			$childPath = $path === '' ? (string) $key : $path . '.' . (string) $key;
			$existing = $left[$key];
			if (is_array($existing) && is_array($value)) {
				$replacements[$key] = self::mergeBranches($existing, $value, $childPath, $depth + 1);

				continue;
			}

			throw new MappingException(sprintf("Conflicting dotted-key path '%s'.", $childPath));
		}

		return array_replace($left, $replacements);
	}

	/**
	 * @return non-empty-list<string>
	 */
	public static function parseSegments(string $key): array
	{
		if ($key === '' || str_starts_with($key, '.') || str_ends_with($key, '.') || str_contains($key, '..')) {
			throw new MappingException(sprintf("Malformed dotted key '%s'.", $key));
		}

		$segments = explode('.', $key, MappingNode::MAX_DEPTH + 1);
		if (count($segments) > MappingNode::MAX_DEPTH) {
			throw new MappingException(sprintf(
				"Maximum dotted-key depth of %d exceeded at path '%s'.",
				MappingNode::MAX_DEPTH,
				$key,
			));
		}

		return $segments;
	}
}
