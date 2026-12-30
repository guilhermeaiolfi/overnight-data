<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use ON\Data\Record\KeyTuple;
use PHPUnit\Framework\TestCase;
use stdClass;

final class KeyTupleTest extends TestCase
{
	public function testExtractReturnsTupleOnlyForNonNullScalars(): void
	{
		self::assertSame([1, 'abc'], KeyTuple::extract(['id', 'code'], ['id' => 1, 'code' => 'abc', 'extra' => true]));
		self::assertNull(KeyTuple::extract(['id', 'code'], ['id' => 1]));
		self::assertNull(KeyTuple::extract(['id', 'code'], ['id' => 1, 'code' => null]));
		self::assertSame([1.5], KeyTuple::extract(['id'], ['id' => 1.5]));
		self::assertSame([true], KeyTuple::extract(['id'], ['id' => true]));
		self::assertSame(KeyTuple::encode([0.0]), KeyTuple::encode([-0.0]));
		self::assertNull(KeyTuple::extract(['id'], ['id' => new stdClass()]));
	}

	public function testEncodeSpecDisambiguatesFieldBoundaries(): void
	{
		self::assertNotSame(KeyTuple::encodeSpec(['a', 'b']), KeyTuple::encodeSpec(['ab']));
		self::assertSame(KeyTuple::encodeSpec(['tenant_id', 'id']), KeyTuple::encodeSpec(['tenant_id', 'id']));
	}

	public function testEncodeDistinguishesIntFromStringAndDelimiters(): void
	{
		self::assertNotSame(KeyTuple::encode([1]), KeyTuple::encode(['1']));
		self::assertNotSame(KeyTuple::encode([16]), KeyTuple::encode(['16']));
		self::assertNotSame(KeyTuple::encodeValue('42'), KeyTuple::encodeValue('042'));
		self::assertNotSame(KeyTuple::encodeValue(true), KeyTuple::encodeValue(1));
		self::assertNotSame(KeyTuple::encodeValue(false), KeyTuple::encodeValue(0));
		self::assertNotSame(KeyTuple::encodeValue(1.5), KeyTuple::encodeValue('1.5'));
		self::assertNotSame(KeyTuple::encode(['a|b', 'c']), KeyTuple::encode(['a', 'b|c']));
		self::assertNotSame(KeyTuple::encode(['a;b', 'c']), KeyTuple::encode(['a', 'b;c']));
		self::assertSame(KeyTuple::encode([10, 'abc']), KeyTuple::encode([10, 'abc']));
		self::assertSame(KeyTuple::encode([true, 1.5, 10, 'abc']), KeyTuple::encode([true, 1.5, 10, 'abc']));
	}
}
