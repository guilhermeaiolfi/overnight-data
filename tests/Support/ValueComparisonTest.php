<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use ON\Data\Support\Exception\ImmutableValueException;
use ON\Data\Support\ImmutableValue;
use ON\Data\Support\ValueComparison;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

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

	public function testEqualsComparesDateTimeImmutableByExactInstantAndTimezone(): void
	{
		$a = new DateTimeImmutable('2026-01-01T12:00:00.123456', new DateTimeZone('UTC'));
		$b = new DateTimeImmutable('2026-01-01T12:00:00.123456', new DateTimeZone('UTC'));
		$diffMicro = new DateTimeImmutable('2026-01-01T12:00:00.123457', new DateTimeZone('UTC'));
		$sameInstantOtherTz = $a->setTimezone(new DateTimeZone('America/Sao_Paulo'));
		$diffInstant = new DateTimeImmutable('2026-01-01T13:00:00.123456', new DateTimeZone('UTC'));

		self::assertTrue(ValueComparison::equals($a, $a));
		self::assertTrue(ValueComparison::equals($a, $b));
		self::assertFalse(ValueComparison::equals($a, $diffMicro));
		self::assertFalse(ValueComparison::equals($a, $sameInstantOtherTz));
		self::assertFalse(ValueComparison::equals($a, $diffInstant));
	}

	public function testEqualsRejectsMalformedOrSubclassedDateTimeImmutable(): void
	{
		$uninitialized = (new ReflectionClass(DateTimeImmutable::class))->newInstanceWithoutConstructor();
		$valid = new DateTimeImmutable('2026-01-01T12:00:00Z');

		$this->expectException(ImmutableValueException::class);
		ValueComparison::equals($uninitialized, $valid);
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

	public function testEqualsComparesReadonlyValueObjectsRecursivelyAndStrictly(): void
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

	public function testEqualsReturnsFalseForDistinctMutableObjects(): void
	{
		$stdA = (object) ['x' => 1];
		$stdB = (object) ['x' => 1];
		$stdC = (object) ['x' => '1'];

		self::assertTrue(ValueComparison::equals($stdA, $stdA));
		self::assertFalse(ValueComparison::equals($stdA, $stdB));
		self::assertFalse(ValueComparison::equals($stdA, $stdC));

		$dateA = new DateTime('2026-01-01T12:00:00Z');
		$dateB = new DateTime('2026-01-01T12:00:00Z');
		self::assertTrue(ValueComparison::equals($dateA, $dateA));
		self::assertFalse(ValueComparison::equals($dateA, $dateB));

		$mutA = new ComparisonMutableBox(1);
		$mutB = new ComparisonMutableBox(1);
		self::assertTrue(ValueComparison::equals($mutA, $mutA));
		self::assertFalse(ValueComparison::equals($mutA, $mutB));
	}

	public function testEqualsThrowsWhenDepthLimitIsExceeded(): void
	{
		$left = [];
		$right = [];
		$l = &$left;
		$r = &$right;
		for ($i = 0; $i <= ImmutableValue::MAX_DEPTH + 1; ++$i) {
			$l['next'] = [];
			$r['next'] = [];
			$l = &$l['next'];
			$r = &$r['next'];
		}
		unset($l, $r);

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('depth limit');
		ValueComparison::equals($left, $right);
	}

	public function testEqualsThrowsOnSeparateCyclicArrays(): void
	{
		$left = [];
		$left['self'] = &$left;
		$right = [];
		$right['self'] = &$right;

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('depth limit');
		ValueComparison::equals($left, $right);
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

final class ComparisonMutableBox
{
	public function __construct(public int $value)
	{
	}
}
