<?php

declare(strict_types=1);

namespace ON\Data\Support;

use function is_object;

/** Canonical value equality before storage conversion. */
final class ValueComparison
{
	private function __construct()
	{
	}

	public static function equals(mixed $left, mixed $right): bool
	{
		return $left === $right || (is_object($left) && is_object($right) && $left == $right);
	}
}
