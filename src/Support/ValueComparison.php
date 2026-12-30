<?php

declare(strict_types=1);

namespace ON\Data\Support;

use DateTimeImmutable;
use ON\Data\Support\Exception\ImmutableValueException;
use ReflectionClass;

/** Canonical value equality before storage conversion. */
final class ValueComparison
{
	private function __construct()
	{
	}

	public static function equals(mixed $left, mixed $right): bool
	{
		return self::compare($left, $right, 0);
	}

	private static function compare(mixed $left, mixed $right, int $depth): bool
	{
		if ($depth > ImmutableValue::MAX_DEPTH) {
			throw new ImmutableValueException('Value exceeds the comparison depth limit.');
		}
		// Native array identity can fatally recurse on two separate cyclic arrays.
		if (! is_array($left) && $left === $right) {
			return true;
		}
		if (is_object($left) && is_object($right) && $left::class === $right::class) {
			if ($left::class === DateTimeImmutable::class) {
				ImmutableValue::assertDate($left);
				ImmutableValue::assertDate($right);

				return $left->format('U.u') === $right->format('U.u')
					&& $left->getTimezone()->getName() === $right->getTimezone()->getName();
			}

			$type = new ReflectionClass($left);
			do {
				if ($type->isInternal() || ! $type->isReadOnly()) {
					return false;
				}
			} while ($type = $type->getParentClass());

			$left = get_mangled_object_vars($left);
			$right = get_mangled_object_vars($right);
		}

		if (! is_array($left) || ! is_array($right) || count($left) !== count($right) || array_keys($left) !== array_keys($right)) {
			return false;
		}
		foreach ($left as $key => $value) {
			if (! self::compare($value, $right[$key], $depth + 1)) {
				return false;
			}
		}

		return true;
	}
}
