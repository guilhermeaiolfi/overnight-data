<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use ON\Data\Support\Exception\ValueSnapshotException;
use ON\Data\Support\ValueSnapshot;
use PHPUnit\Framework\TestCase;
use SplObjectStorage;
use stdClass;

enum SnapshotSampleEnum: string
{
	case Active = 'active';
}

final readonly class ImmutableSchedule
{
	public function __construct(
		public DateTimeImmutable $at,
		public SnapshotSampleEnum $status,
	) {
	}
}

final readonly class MutableDateSchedule
{
	public function __construct(public DateTime $at)
	{
	}
}

final class MutableSnapshotBox
{
	public function __construct(public int $value)
	{
	}
}

final class ValueSnapshotTest extends TestCase
{
	public function testCaptureDistinguishesArraysObjectsDatesAndTimezones(): void
	{
		self::assertSame(1, ValueSnapshot::capture(1));
		self::assertSame(SnapshotSampleEnum::Active, ValueSnapshot::capture(SnapshotSampleEnum::Active));
		self::assertNull(ValueSnapshot::capture(null));

		$arraySnap = ValueSnapshot::capture(['a' => 1]);
		$objectSnap = ValueSnapshot::capture((object) ['a' => 1]);
		self::assertNotSame($arraySnap, $objectSnap);

		$utc = new DateTimeImmutable('2026-01-01T00:00:00+00:00');
		$sp = $utc->setTimezone(new DateTimeZone('America/Sao_Paulo'));
		self::assertNotSame(ValueSnapshot::capture($utc), ValueSnapshot::capture($sp));

		$mutableUtc = new DateTime('2026-01-01T00:00:00+00:00');
		$mutableSp = (clone $mutableUtc)->setTimezone(new DateTimeZone('America/Sao_Paulo'));
		self::assertNotSame(ValueSnapshot::capture($mutableUtc), ValueSnapshot::capture($mutableSp));
		self::assertNotSame(ValueSnapshot::capture($utc), ValueSnapshot::capture($mutableUtc));
	}

	public function testSharedNonCyclicDescendantsAreAllowed(): void
	{
		$leaf = new MutableSnapshotBox(7);
		$root = ['first' => $leaf, 'second' => $leaf];

		$first = ValueSnapshot::capture($root);
		$leaf->value = 8;
		$second = ValueSnapshot::capture($root);

		self::assertNotSame($first, $second);
	}

	public function testCopyPreservesImmutableDatesAndDeepCopiesStdClassAndMutableDates(): void
	{
		$date = new DateTimeImmutable('2026-01-01T12:00:00+00:00');
		$schedule = new ImmutableSchedule($date, SnapshotSampleEnum::Active);
		self::assertSame($date, ValueSnapshot::copy($date));
		self::assertSame($schedule, ValueSnapshot::copy($schedule));

		$mutableDate = new DateTime('2026-01-01T12:00:00+00:00');
		$copiedDate = ValueSnapshot::copy($mutableDate);
		self::assertInstanceOf(DateTime::class, $copiedDate);
		self::assertNotSame($mutableDate, $copiedDate);
		$copiedDate->modify('+1 day');
		self::assertSame('2026-01-01', $mutableDate->format('Y-m-d'));

		$bag = (object) ['nested' => (object) ['count' => 1], 'at' => $mutableDate];
		$copiedBag = ValueSnapshot::copy($bag);
		self::assertInstanceOf(stdClass::class, $copiedBag);
		self::assertNotSame($bag, $copiedBag);
		self::assertNotSame($bag->nested, $copiedBag->nested);
		self::assertNotSame($bag->at, $copiedBag->at);
		$copiedBag->nested->count = 2;
		self::assertSame(1, $bag->nested->count);
	}

	public function testCopyRejectsMutableUserlandObjectsAndReadonlyWrappersContainingMutableObjects(): void
	{
		foreach ([new MutableSnapshotBox(1), new MutableDateSchedule(new DateTime('2026-01-01'))] as $value) {
			try {
				ValueSnapshot::copy($value);
				self::fail('Expected ValueSnapshotException for mutable object.');
			} catch (ValueSnapshotException $error) {
				self::assertStringContainsString('Cannot isolate mutable object', $error->getMessage());
			}
		}
	}

	public function testUnsupportedValuesCyclesAndLimitsFailWithValueSnapshotException(): void
	{
		$cycle = new stdClass();
		$cycle->self = $cycle;
		$recursive = [];
		$recursive[] = &$recursive;
		$resource = fopen('php://memory', 'rb');

		try {
			foreach ([new SplObjectStorage(), new class () extends SplObjectStorage {}, $cycle, $recursive, $resource] as $invalid) {
				$this->assertThrowsSnapshotException(static fn () => ValueSnapshot::capture($invalid));
			}

			$tooDeep = 1;
			for ($i = 0; $i < 33; ++$i) {
				$tooDeep = [$tooDeep];
			}
			$this->assertThrowsSnapshotException(static fn () => ValueSnapshot::capture($tooDeep));

			$tooLarge = array_fill(0, 4096, 1);
			$this->assertThrowsSnapshotException(static fn () => ValueSnapshot::capture($tooLarge));
		} finally {
			if (is_resource($resource)) {
				fclose($resource);
			}
		}
	}

	public function testBoundaryDepthAndSizeSucceed(): void
	{
		$depth32 = 1;
		for ($i = 0; $i < 32; ++$i) {
			$depth32 = [$depth32];
		}
		self::assertIsArray(ValueSnapshot::capture($depth32));

		$size4096 = array_fill(0, 4095, 1);
		self::assertIsArray(ValueSnapshot::capture($size4096));
	}

	/** @param callable(): mixed $callback */
	private function assertThrowsSnapshotException(callable $callback): void
	{
		try {
			$callback();
			self::fail('Expected ValueSnapshotException.');
		} catch (ValueSnapshotException) {
			$this->addToAssertionCount(1);
		}
	}
}
