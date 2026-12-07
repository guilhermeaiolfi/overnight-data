<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Canonical value comparison across flush compilation and execution.
 *
 * @internal
 */
final class ValueEquality
{
	public static function equals(mixed $left, mixed $right): bool
	{
		if ($left instanceof DateTimeInterface && $right instanceof DateTimeInterface) {
			$utc = new DateTimeZone('UTC');
			$leftUtc = DateTimeImmutable::createFromInterface($left)->setTimezone($utc);
			$rightUtc = DateTimeImmutable::createFromInterface($right)->setTimezone($utc);

			return $leftUtc->format('Y-m-d H:i:s.u') === $rightUtc->format('Y-m-d H:i:s.u');
		}

		return $left === $right;
	}
}
