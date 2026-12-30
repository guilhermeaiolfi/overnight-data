<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use ON\Data\Support\ValueComparison;
use PHPUnit\Framework\TestCase;
use SplObjectStorage;

final class ValueComparisonTest extends TestCase
{
	public function testEqualsDistinguishesScalarsAndEnumsStrictly(): void
	{
		self::assertTrue(ValueComparison::equals(1, 1));
		self::assertTrue(ValueComparison::equals('abc', 'abc'));
		self::assertTrue(ValueComparison::equals(null, null));
		self::assertTrue(ValueComparison::equals(ComparisonSuit::Hearts, ComparisonSuit::Hearts));
		self::assertTrue(ValueComparison::equals(ComparisonStatus::Active, ComparisonStatus::Active));
		self::assertFalse(ValueComparison::equals(1, '1'));
		self::assertFalse(ValueComparison::equals(0, false));
		self::assertFalse(ValueComparison::equals(0, null));
		self::assertFalse(ValueComparison::equals(ComparisonSuit::Hearts, ComparisonSuit::Spades));
		self::assertFalse(ValueComparison::equals(ComparisonStatus::Active, 'active'));
	}

	public function testEqualsComparesDatesByExactInstantTimezoneAndClass(): void
	{
		$a = new DateTimeImmutable('2026-01-01T12:00:00.123456', new DateTimeZone('UTC'));
		$b = new DateTimeImmutable('2026-01-01T12:00:00.123456', new DateTimeZone('UTC'));
		$diffMicro = new DateTimeImmutable('2026-01-01T12:00:00.123457', new DateTimeZone('UTC'));
		$sameInstantOtherTz = $a->setTimezone(new DateTimeZone('America/Sao_Paulo'));
		$diffInstant = new DateTimeImmutable('2026-01-01T13:00:00.123456', new DateTimeZone('UTC'));
		$mutA = new DateTime('2026-01-01T12:00:00.123456', new DateTimeZone('UTC'));
		$mutB = new DateTime('2026-01-01T12:00:00.123456', new DateTimeZone('UTC'));

		self::assertTrue(ValueComparison::equals($a, $a));
		self::assertTrue(ValueComparison::equals($a, $b));
		self::assertFalse(ValueComparison::equals($a, $diffMicro));
		self::assertFalse(ValueComparison::equals($a, $sameInstantOtherTz));
		self::assertFalse(ValueComparison::equals($a, $diffInstant));
		self::assertTrue(ValueComparison::equals($mutA, $mutB));
		self::assertFalse(ValueComparison::equals($a, $mutA));
	}

	public function testEqualsComparesArraysRecursivelyAndStrictly(): void
	{
		self::assertTrue(ValueComparison::equals(['a' => 1, 'b' => ['x' => true]], ['a' => 1, 'b' => ['x' => true]]));
		self::assertFalse(ValueComparison::equals(['n' => 1], ['n' => '1']));
		self::assertFalse(ValueComparison::equals(['a' => 1, 'b' => 2], ['b' => 2, 'a' => 1]));
		self::assertFalse(ValueComparison::equals([1, 2], [1, 2, 3]));

		$d1 = new DateTimeImmutable('2026-01-01T12:00:00Z');
		$d2 = new DateTimeImmutable('2026-01-01T12:00:00Z');
		self::assertTrue(ValueComparison::equals(['at' => $d1], ['at' => $d2]));
	}

	public function testEqualsComparesSameClassUserlandValueObjectsStrictly(): void
	{
		$a = new ComparisonMoney(100, 'BRL', new DateTimeImmutable('2026-01-01T00:00:00Z'), ['tag' => 1]);
		$b = new ComparisonMoney(100, 'BRL', new DateTimeImmutable('2026-01-01T00:00:00Z'), ['tag' => 1]);
		$diffType = new ComparisonMoney(100, 'BRL', new DateTimeImmutable('2026-01-01T00:00:00Z'), ['tag' => '1']);
		$childA = new ComparisonTaggedMoney(100, 'BRL', new DateTimeImmutable('2026-01-01T00:00:00Z'), ['tag' => 1], 'promo');
		$childB = new ComparisonTaggedMoney(100, 'BRL', new DateTimeImmutable('2026-01-01T00:00:00Z'), ['tag' => 1], 'promo');
		$childC = new ComparisonTaggedMoney(100, 'BRL', new DateTimeImmutable('2026-01-01T00:00:00Z'), ['tag' => 1], 'other');

		self::assertTrue(ValueComparison::equals($a, $b));
		self::assertFalse(ValueComparison::equals($a, $diffType));
		self::assertFalse(ValueComparison::equals($a, $childA));
		self::assertTrue(ValueComparison::equals($childA, $childB));
		self::assertFalse(ValueComparison::equals($childA, $childC));
	}

	public function testEqualsComparesInternalObjectsByIdentityOnly(): void
	{
		$s1 = new SplObjectStorage();
		$s2 = new SplObjectStorage();
		$c1 = static fn (): int => 1;
		$c2 = static fn (): int => 1;

		self::assertTrue(ValueComparison::equals($s1, $s1));
		self::assertFalse(ValueComparison::equals($s1, $s2));
		self::assertTrue(ValueComparison::equals($c1, $c1));
		self::assertFalse(ValueComparison::equals($c1, $c2));
	}

	public function testEqualsReturnsFalseForCyclicArraysWithoutThrowing(): void
	{
		$left = [];
		$left['self'] = &$left;
		$right = [];
		$right['self'] = &$right;

		self::assertFalse(ValueComparison::equals($left, $right));
	}
}

enum ComparisonSuit
{
	case Hearts;
	case Spades;
}

enum ComparisonStatus: string
{
	case Active = 'active';
}

readonly class ComparisonMoney
{
	/** @param array<string, mixed> $meta */
	public function __construct(
		public int $amount,
		private string $currency,
		public DateTimeImmutable $at,
		public array $meta,
	) {
	}

	public function getCurrency(): string
	{
		return $this->currency;
	}
}

final readonly class ComparisonTaggedMoney extends ComparisonMoney
{
	/** @param array<string, mixed> $meta */
	public function __construct(
		int $amount,
		string $currency,
		DateTimeImmutable $at,
		array $meta,
		private string $label,
	) {
		parent::__construct($amount, $currency, $at, $meta);
	}

	public function getLabel(): string
	{
		return $this->label;
	}
}
