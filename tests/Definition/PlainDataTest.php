<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Internal\PlainData;
use PHPUnit\Framework\TestCase;
use ReflectionReference;
use stdClass;

final class PlainDataTest extends TestCase
{
	public function testSanitizeAllowsPlainScalarsNullAndNestedArrays(): void
	{
		$input = [
			'string' => 'value',
			'int' => 42,
			'float' => 3.14,
			'bool' => true,
			'null' => null,
			'empty' => [],
			'nested' => [
				'list' => [1, 'two', false, null],
			],
		];

		self::assertSame($input, PlainData::sanitize($input, 'test'));
		self::assertSame('ok', PlainData::sanitize('ok', 'test'));
		self::assertSame(0, PlainData::sanitize(0, 'test'));
		self::assertNull(PlainData::sanitize(null, 'test'));
	}

	public function testSanitizeDetachesScalarAndArrayReferences(): void
	{
		$scalar = 'initial';
		$nested = ['a' => 1];
		$input = [
			'scalar' => &$scalar,
			'first' => &$nested,
			'second' => &$nested,
		];

		$sanitized = PlainData::sanitizeArray($input, 'test');

		$scalar = 'mutated';
		$nested['a'] = 99;

		self::assertSame('initial', $sanitized['scalar']);
		self::assertSame(['a' => 1], $sanitized['first']);
		self::assertSame(['a' => 1], $sanitized['second']);
		self::assertNull(ReflectionReference::fromArrayElement($sanitized, 'scalar'));
		self::assertNull(ReflectionReference::fromArrayElement($sanitized, 'first'));
		self::assertNull(ReflectionReference::fromArrayElement($sanitized, 'second'));
	}

	public function testSanitizeRejectsDirectSelfReferentialArrayCycle(): void
	{
		$cycle = ['name' => 'loop'];
		$cycle['self'] = &$cycle;

		$this->expectException(InvalidDefinitionDataException::class);
		$this->expectExceptionMessage('self-referential array cycle');

		PlainData::sanitize($cycle, 'metadata.cycle');
	}

	public function testSanitizeRejectsIndirectMutualArrayCycle(): void
	{
		$a = ['label' => 'a'];
		$b = ['label' => 'b', 'a' => &$a];
		$a['b'] = &$b;

		$this->expectException(InvalidDefinitionDataException::class);
		$this->expectExceptionMessage('self-referential array cycle');

		PlainData::sanitize($a, 'metadata.mutual');
	}

	public function testSanitizeRejectsObjectsClosuresAndResourcesWithPathContext(): void
	{
		try {
			PlainData::sanitize(['nested' => ['obj' => new stdClass()]], 'metadata.payload');
			self::fail('Expected object payload to be rejected.');
		} catch (InvalidDefinitionDataException $exception) {
			self::assertStringContainsString('metadata.payload[nested][obj]', $exception->getMessage());
			self::assertStringContainsString(stdClass::class, $exception->getMessage());
		}

		try {
			PlainData::sanitize(['cb' => static fn (): int => 1], 'metadata.hooks');
			self::fail('Expected closure payload to be rejected.');
		} catch (InvalidDefinitionDataException $exception) {
			self::assertStringContainsString('metadata.hooks[cb]', $exception->getMessage());
			self::assertStringContainsString('Closure', $exception->getMessage());
		}

		$stream = fopen('php://memory', 'rb');
		self::assertIsResource($stream);

		try {
			PlainData::sanitize(['stream' => $stream], 'metadata.io');
			self::fail('Expected resource payload to be rejected.');
		} catch (InvalidDefinitionDataException $exception) {
			self::assertStringContainsString('metadata.io[stream]', $exception->getMessage());
			self::assertStringContainsString('resource', $exception->getMessage());
		} finally {
			fclose($stream);
		}
	}

	public function testRequireTypedHelpersValidateTypes(): void
	{
		$state = [
			's' => 'hi',
			'ns' => null,
			'i' => 10,
			'ni' => null,
			'b' => true,
			'nb' => null,
			'a' => ['x' => 1],
			'na' => null,
		];

		self::assertSame('hi', PlainData::requireString($state, 's', 'Ctx'));
		self::assertNull(PlainData::requireNullableString($state, 'ns', 'Ctx'));
		self::assertSame(10, PlainData::requireInt($state, 'i', 'Ctx'));
		self::assertNull(PlainData::requireNullableInt($state, 'ni', 'Ctx'));
		self::assertTrue(PlainData::requireBool($state, 'b', 'Ctx'));
		self::assertNull(PlainData::requireNullableBool($state, 'nb', 'Ctx'));
		self::assertSame(['x' => 1], PlainData::requireArray($state, 'a', 'Ctx'));
		self::assertNull(PlainData::requireNullableArray($state, 'na', 'Ctx'));

		$this->expectException(InvalidDefinitionDataException::class);
		$this->expectExceptionMessage('Option "s" in Ctx must be an int, string given.');
		PlainData::requireInt($state, 's', 'Ctx');
	}
}
