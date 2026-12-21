<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\ORM\Exception\SyncException;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use TypeError;

/** @internal Checks the same weak scalar assignment used by the object mapper. */
final class PropertyAssignment
{
	public static function convert(ReflectionProperty $property, mixed $value): mixed
	{
		$type = $property->getType();
		if ($type === null || self::accepts($type, $value, $property)) {
			return $value;
		}

		$types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
		$scalars = [];
		foreach ($types as $member) {
			if ($member instanceof ReflectionNamedType) {
				$scalars[$member->getName()] = true;
			}
		}

		// PHP prefers the numeric string's own numeric type in an int|float union.
		if (isset($scalars['int'], $scalars['float']) && is_string($value) && is_numeric($value)) {
			$value += 0;

			return $value;
		}

		$coercions = [
			'int' => static fn (int $v): int => $v,
			'float' => static fn (float $v): float => $v,
			'string' => static fn (string $v): string => $v,
			'bool' => static fn (bool $v): bool => $v,
		];
		foreach (array_intersect_key($coercions, $scalars) as $coerce) {
			try {
				return (new ReflectionFunction($coerce))->invoke($value);
			} catch (TypeError) {
				// Union assignment tries the next compatible scalar type.
			}
		}

		throw new SyncException(sprintf(
			"Cannot reconcile %s::\$%s of type %s with a %s value.",
			$property->getDeclaringClass()->getName(),
			$property->getName(),
			$type,
			get_debug_type($value),
		));
	}

	private static function accepts(ReflectionType $type, mixed $value, ReflectionProperty $property): bool
	{
		if ($value === null) {
			return $type->allowsNull();
		}
		if ($type instanceof ReflectionUnionType) {
			foreach ($type->getTypes() as $member) {
				if (self::accepts($member, $value, $property)) {
					return true;
				}
			}

			return false;
		}
		if ($type instanceof ReflectionIntersectionType) {
			foreach ($type->getTypes() as $member) {
				if (! self::accepts($member, $value, $property)) {
					return false;
				}
			}

			return true;
		}
		if (! $type instanceof ReflectionNamedType) {
			return false;
		}

		$name = $type->getName();

		return match ($name) {
			'mixed' => true,
			'array' => is_array($value),
			'iterable' => is_iterable($value),
			'object' => is_object($value),
			'bool' => is_bool($value),
			'true' => $value === true,
			'false' => $value === false,
			'int' => is_int($value),
			'float' => is_float($value),
			'string' => is_string($value),
			'self' => is_object($value) && is_a($value, $property->getDeclaringClass()->getName()),
			'parent' => is_object($value) && is_a($value, get_parent_class($property->getDeclaringClass()->getName()) ?: ''),
			default => is_object($value) && is_a($value, $name),
		};
	}
}
