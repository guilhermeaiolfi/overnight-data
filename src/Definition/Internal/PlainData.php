<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use Closure;
use InvalidArgumentException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ReflectionReference;

/**
 * Validates and sanitizes cacheable plain-data values for definition state.
 *
 * Plain data consists exclusively of scalars (string, int, float, bool), null,
 * and nested arrays of plain data. PHP references are stripped on copy and
 * self-referential array cycles are rejected immediately.
 *
 * @internal
 */
final class PlainData
{
	/**
	 * Validate plain-data constraints, detect reference cycles, and detach PHP references.
	 */
	public static function sanitize(mixed $value, string $path = 'root'): mixed
	{
		if ($value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value)) {
			return $value;
		}

		if (is_array($value)) {
			return self::sanitizeArrayInternal($value, $path, []);
		}

		throw self::invalidValueException($value, $path);
	}

	/**
	 * @param array<array-key, mixed> $value
	 * @return array<array-key, mixed>
	 */
	public static function sanitizeArray(array $value, string $path = 'root'): array
	{
		return self::sanitizeArrayInternal($value, $path, []);
	}

	/**
	 * Validate a named option against a declared scalar/array type and detach array references.
	 */
	public static function validateOption(mixed $value, string $key, string $type, string $context): mixed
	{
		$state = [$key => $value];

		return match ($type) {
			'string' => self::requireString($state, $key, $context),
			'?string' => self::requireNullableString($state, $key, $context),
			'int' => self::requireInt($state, $key, $context),
			'?int' => self::requireNullableInt($state, $key, $context),
			'float' => self::requireFloat($state, $key, $context),
			'?float' => self::requireNullableFloat($state, $key, $context),
			'bool' => self::requireBool($state, $key, $context),
			'?bool' => self::requireNullableBool($state, $key, $context),
			'array' => self::requireArray($state, $key, $context),
			'?array' => self::requireNullableArray($state, $key, $context),
			default => throw new InvalidArgumentException(sprintf('Unsupported option type "%s" for "%s" in %s.', $type, $key, $context)),
		};
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireString(array $state, string $key, string $context): string
	{
		$value = $state[$key] ?? null;
		if (! is_string($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be a string, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireNullableString(array $state, string $key, string $context): ?string
	{
		$value = $state[$key] ?? null;
		if ($value !== null && ! is_string($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be a string or null, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireInt(array $state, string $key, string $context): int
	{
		$value = $state[$key] ?? null;
		if (! is_int($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be an int, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireNullableInt(array $state, string $key, string $context): ?int
	{
		$value = $state[$key] ?? null;
		if ($value !== null && ! is_int($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be an int or null, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireFloat(array $state, string $key, string $context): float
	{
		$value = $state[$key] ?? null;
		if (! is_float($value) && ! is_int($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be a float, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return (float) $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireNullableFloat(array $state, string $key, string $context): ?float
	{
		$value = $state[$key] ?? null;
		if ($value === null) {
			return null;
		}

		if (! is_float($value) && ! is_int($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be a float or null, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return (float) $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireBool(array $state, string $key, string $context): bool
	{
		$value = $state[$key] ?? null;
		if (! is_bool($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be a bool, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	public static function requireNullableBool(array $state, string $key, string $context): ?bool
	{
		$value = $state[$key] ?? null;
		if ($value !== null && ! is_bool($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be a bool or null, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<array-key, mixed>
	 */
	public static function requireArray(array $state, string $key, string $context): array
	{
		$value = $state[$key] ?? null;
		if (! is_array($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be an array, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return self::sanitizeArrayInternal($value, sprintf('%s.%s', $context, $key), []);
	}

	/**
	 * @param array<string, mixed> $state
	 * @return array<array-key, mixed>|null
	 */
	public static function requireNullableArray(array $state, string $key, string $context): ?array
	{
		$value = $state[$key] ?? null;
		if ($value === null) {
			return null;
		}

		if (! is_array($value)) {
			throw new InvalidDefinitionDataException(sprintf(
				'Option "%s" in %s must be an array or null, %s given.',
				$key,
				$context,
				get_debug_type($value),
			));
		}

		return self::sanitizeArrayInternal($value, sprintf('%s.%s', $context, $key), []);
	}

	/**
	 * @param array<array-key, mixed> $value
	 * @param array<string, true> $seenRefs
	 * @return array<array-key, mixed>
	 */
	private static function sanitizeArrayInternal(array $value, string $path, array $seenRefs): array
	{
		if ($value === []) {
			return [];
		}

		$result = [];

		foreach ($value as $key => $nestedValue) {
			if ($nestedValue === null || is_scalar($nestedValue)) {
				// By-value assignment detaches any PHP reference on scalar elements.
				$result[$key] = $nestedValue;

				continue;
			}

			$nestedPath = $path . '[' . $key . ']';
			if (is_array($nestedValue)) {
				$ref = ReflectionReference::fromArrayElement($value, $key);
				if ($ref !== null) {
					$refId = $ref->getId();
					if (isset($seenRefs[$refId])) {
						throw new InvalidDefinitionDataException(sprintf(
							'Definition data at %s contains a self-referential array cycle.',
							$nestedPath,
						));
					}

					$seenRefs[$refId] = true;
					$result[$key] = self::sanitizeArrayInternal($nestedValue, $nestedPath, $seenRefs);
					unset($seenRefs[$refId]);

					continue;
				}

				$result[$key] = self::sanitizeArrayInternal($nestedValue, $nestedPath, $seenRefs);

				continue;
			}

			throw self::invalidValueException($nestedValue, $nestedPath);
		}

		return $result;
	}

	private static function invalidValueException(mixed $value, string $path): InvalidDefinitionDataException
	{
		if ($value instanceof Closure) {
			return new InvalidDefinitionDataException(sprintf(
				'Definition data at %s cannot contain a Closure.',
				$path,
			));
		}

		if (is_object($value)) {
			return new InvalidDefinitionDataException(sprintf(
				'Definition data at %s cannot contain object data (%s).',
				$path,
				$value::class,
			));
		}

		if (is_resource($value)) {
			return new InvalidDefinitionDataException(sprintf(
				'Definition data at %s cannot contain resource data.',
				$path,
			));
		}

		return new InvalidDefinitionDataException(sprintf(
			'Definition data at %s contains unsupported data (%s).',
			$path,
			get_debug_type($value),
		));
	}
}
