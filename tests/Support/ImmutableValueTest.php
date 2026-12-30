<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use ON\Data\Support\Exception\ImmutableValueException;
use ON\Data\Support\ImmutableValue;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use SplObjectStorage;

final class ImmutableValueTest extends TestCase
{
	public function testZeroCostPassthroughForImmutableLeafValues(): void
	{
		$date = new DateTimeImmutable('2026-06-18T13:45:12.000123', new DateTimeZone('UTC'));
		$inner = new IsolatedLeafVo('BRL', 100);
		// Shared non-cyclic DAG references inside a readonly VO are allowed.
		$vo = new IsolatedCompositeVo($inner, $inner, $date, ['tags' => ['php', 'orm']]);

		self::assertNull(ImmutableValue::isolate(null));
		self::assertSame(42, ImmutableValue::isolate(42));
		self::assertSame(3.14, ImmutableValue::isolate(3.14));
		self::assertSame('hello', ImmutableValue::isolate('hello'));
		self::assertTrue(ImmutableValue::isolate(true));
		self::assertSame(IsolatedEnum::Alpha, ImmutableValue::isolate(IsolatedEnum::Alpha));
		self::assertSame(IsolatedBackedEnum::Ready, ImmutableValue::isolate(IsolatedBackedEnum::Ready));
		self::assertSame($date, ImmutableValue::isolate($date));
		self::assertSame($vo, ImmutableValue::isolate($vo));
	}

	public function testRecursivelyDetachesPhpReferencesInArrays(): void
	{
		$flat = 'before';
		$nested = 'inner-before';
		$input = [
			'flat' => &$flat,
			'deep' => ['nested' => &$nested],
		];

		$isolated = ImmutableValue::isolate($input);
		$isolatedArray = ImmutableValue::isolateArray($input);

		$flat = 'after';
		$nested = 'inner-after';

		self::assertSame(['flat' => 'before', 'deep' => ['nested' => 'inner-before']], $isolated);
		self::assertSame(['flat' => 'before', 'deep' => ['nested' => 'inner-before']], $isolatedArray);
	}

	public function testRejectsReadonlyObjectHoldingDirectArrayReference(): void
	{
		$ref = 'before';
		$vo = new IsolatedArrayHolder(['x' => &$ref]);

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('Reference inside a readonly object');
		ImmutableValue::isolate($vo);
	}

	public function testRejectsReadonlyObjectHoldingNestedArrayReference(): void
	{
		$ref = 'before';
		$vo = new IsolatedArrayHolder(['outer' => ['inner' => &$ref]]);

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('Reference inside a readonly object');
		ImmutableValue::isolate($vo);
	}

	public function testRejectsMutableDateTime(): void
	{
		$this->expectException(ImmutableValueException::class);
		ImmutableValue::isolate(new DateTime('2026-01-01T00:00:00Z'));
	}

	public function testRejectsDateTimeImmutableSubclass(): void
	{
		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('Unsupported date subclass');
		ImmutableValue::isolate(new CustomDateTimeImmutable('2026-01-01T00:00:00Z'));
	}

	public function testRejectsUninitializedDateTimeImmutable(): void
	{
		$uninitialized = (new ReflectionClass(DateTimeImmutable::class))->newInstanceWithoutConstructor();

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('Malformed date object');
		ImmutableValue::isolate($uninitialized);
	}

	public function testRejectsDateTimeImmutableWithDynamicProperty(): void
	{
		$date = new DateTimeImmutable('2026-01-01T00:00:00Z');
		@$date->extra = 'mutated';

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('dynamic properties');
		ImmutableValue::isolate($date);
	}

	public function testRejectsStdClass(): void
	{
		$this->expectException(ImmutableValueException::class);
		ImmutableValue::isolate((object) ['a' => 1]);
	}

	public function testRejectsNonReadonlyUserlandClass(): void
	{
		$this->expectException(ImmutableValueException::class);
		ImmutableValue::isolate(new NonReadonlyUserlandObject('x'));
	}

	public function testRejectsReadonlyClassWithUninitializedProperty(): void
	{
		$vo = (new ReflectionClass(IsolatedLeafVo::class))->newInstanceWithoutConstructor();

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('Uninitialized property');
		ImmutableValue::isolate($vo);
	}

	public function testRejectsReadonlyClassContainingMutableDescendant(): void
	{
		$vo = new IsolatedArrayHolder(['nested' => new DateTime('2026-01-01')]);

		$this->expectException(ImmutableValueException::class);
		ImmutableValue::isolate($vo);
	}

	public function testRejectsClosure(): void
	{
		$this->expectException(ImmutableValueException::class);
		ImmutableValue::isolate(static fn (): int => 1);
	}

	public function testRejectsInternalSplObjectStorage(): void
	{
		$this->expectException(ImmutableValueException::class);
		ImmutableValue::isolate(new SplObjectStorage());
	}

	public function testRejectsResource(): void
	{
		$stream = fopen('php://memory', 'rb');
		self::assertIsResource($stream);

		try {
			$this->expectException(ImmutableValueException::class);
			$this->expectExceptionMessage('Unsupported resource');
			ImmutableValue::isolate($stream);
		} finally {
			fclose($stream);
		}
	}

	public function testRejectsCyclicReadonlyObjects(): void
	{
		$reflection = new ReflectionClass(CyclicReadonlyNode::class);
		$a = $reflection->newInstanceWithoutConstructor();
		$b = $reflection->newInstanceWithoutConstructor();
		$prop = new ReflectionProperty(CyclicReadonlyNode::class, 'next');
		$prop->setValue($a, $b);
		$prop->setValue($b, $a);

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('Recursive object');
		ImmutableValue::isolate($a);
	}

	public function testRejectsCyclicArray(): void
	{
		$array = [];
		$array['self'] = &$array;

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('depth or size limit');
		ImmutableValue::isolate($array);
	}

	public function testRejectsValuesExceedingDepthLimit(): void
	{
		$deep = [];
		$cursor = &$deep;
		for ($i = 0; $i <= ImmutableValue::MAX_DEPTH + 1; ++$i) {
			$cursor['next'] = [];
			$cursor = &$cursor['next'];
		}
		unset($cursor);

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('depth or size limit');
		ImmutableValue::isolate($deep);
	}

	public function testRejectsValuesExceedingSizeLimit(): void
	{
		$large = range(1, 4097);

		$this->expectException(ImmutableValueException::class);
		$this->expectExceptionMessage('depth or size limit');
		ImmutableValue::isolate($large);
	}
}

enum IsolatedEnum
{
	case Alpha;
}

enum IsolatedBackedEnum: string
{
	case Ready = 'ready';
}

final readonly class IsolatedLeafVo
{
	public function __construct(
		public string $currency,
		public int $cents,
	) {
	}
}

final readonly class IsolatedCompositeVo
{
	/** @param array<string, mixed> $meta */
	public function __construct(
		public IsolatedLeafVo $first,
		public IsolatedLeafVo $second,
		public DateTimeImmutable $at,
		public array $meta,
	) {
	}
}

final readonly class IsolatedArrayHolder
{
	/** @param array<string, mixed> $items */
	public function __construct(public array $items)
	{
	}
}

final class CustomDateTimeImmutable extends DateTimeImmutable
{
}

final class NonReadonlyUserlandObject
{
	public function __construct(public string $label)
	{
	}
}

final readonly class CyclicReadonlyNode
{
	public function __construct(public ?self $next)
	{
	}
}
