<?php

declare(strict_types=1);

namespace ON\Data\Support;

use DateTimeInterface;
use ReflectionClass;

/** Strict canonical value equality before storage conversion. */
final class ValueComparison
{
	private const MAX_DEPTH = 32;

	private function __construct()
	{
	}

	public static function equals(mixed $left, mixed $right): bool
	{
		return self::compare($left, $right, 0);
	}

	private static function compare(mixed $left, mixed $right, int $depth): bool
	{
		if ($depth > self::MAX_DEPTH) {
			return false;
		}
		if (! is_array($left) && $left === $right) {
			return true;
		}
		if (is_object($left) && is_object($right) && $left::class === $right::class) {
			if ($left instanceof DateTimeInterface) {
				/** @var DateTimeInterface $right */
				return $left->format('U.u') === $right->format('U.u')
					&& $left->getTimezone()->getName() === $right->getTimezone()->getName();
			}
			if ((new ReflectionClass($left))->isInternal()) {
				return false;
			}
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
