<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use DateTimeImmutable;
use ON\Data\Support\ValueComparison;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ValueComparisonTest extends TestCase
{
	public function testEqualsDistinguishesScalarsStrictly(): void
	{
		self::assertTrue(ValueComparison::equals(1, 1));
		self::assertTrue(ValueComparison::equals('abc', 'abc'));
		self::assertTrue(ValueComparison::equals(null, null));
		self::assertFalse(ValueComparison::equals(1, '1'));
		self::assertFalse(ValueComparison::equals(0, false));
		self::assertFalse(ValueComparison::equals(0, null));
	}

	public function testEqualsComparesObjectsByValue(): void
	{
		$a = new DateTimeImmutable('2026-01-01T12:00:00Z');
		$b = new DateTimeImmutable('2026-01-01T12:00:00Z');
		$c = new DateTimeImmutable('2026-01-01T13:00:00Z');

		self::assertTrue(ValueComparison::equals($a, $b));
		self::assertFalse(ValueComparison::equals($a, $c));

		$objA = new stdClass();
		$objA->x = 1;
		$objB = new stdClass();
		$objB->x = 1;
		$objC = new stdClass();
		$objC->x = '1';

		self::assertTrue(ValueComparison::equals($objA, $objB));
		self::assertTrue(ValueComparison::equals($objA, $objC));
	}
}
