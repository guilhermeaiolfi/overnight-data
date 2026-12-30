<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database;

use ON\Data\Database\DatabaseRepresentation;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\JsonDocument;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\IntStatusEnum;

final class DatabaseRepresentationTest extends TestCase
{
	#[TestWith(['int', '42', 42])]
	#[TestWith(['bool', 1, true])]
	#[TestWith(['bool', '1', true])]
	#[TestWith(['decimal', '10.50', '10.5'])]
	#[TestWith(['bigint', '00042', '42'])]
	#[TestWith([IntStatusEnum::class, '1', 1])]
	#[TestWith([IntStatusEnum::class, 1, 1])]
	public function testDatabaseValuesNormalizeToCanonicalStorage(string $type, mixed $raw, mixed $expected): void
	{
		$gateway = ConversionGateway::createDefault();
		$field = LeafNodeResolution::named('value', $type);
		self::assertSame($expected, $gateway->to(DatabaseRepresentation::class, $raw, StorageRepresentation::class, $field));
	}

	#[TestWith(['{}', '{}'])]
	#[TestWith(['[]', '[]'])]
	#[TestWith(['{"0":1}', '{"0":1}'])]
	#[TestWith(['1.0', '1.0'])]
	#[TestWith(['null', 'null'])]
	#[TestWith([null, null])]
	#[TestWith(['{"b": 1, "a": 2}', '{"a":2,"b":1}'])]
	#[TestWith(['[2, {"z":"a","b":1.0}, 1]', '[2,{"b":1.0,"z":"a"},1]'])]
	#[TestWith(['[9223372036854775808,0.100000000000000001]', '[9223372036854775808,0.100000000000000001]'])]
	public function testJsonRoundTrip(?string $raw, ?string $expected): void
	{
		$gateway = ConversionGateway::createDefault();
		$field = LeafNodeResolution::named('meta', 'json');
		$stored = $gateway->to(DatabaseRepresentation::class, $raw, StorageRepresentation::class, $field);
		self::assertSame($expected, $stored);
		$value = $gateway->to(StorageRepresentation::class, $stored, PhpRepresentation::class, $field);
		self::assertSame($expected, $gateway->to(PhpRepresentation::class, $value, StorageRepresentation::class, $field));
	}

	public function testPhpJsonStringsAreScalarsUnlessExplicitlyEncoded(): void
	{
		$gateway = ConversionGateway::createDefault();
		$field = LeafNodeResolution::named('meta', 'json');
		$encode = static fn (mixed $value) => $gateway->to(PhpRepresentation::class, $value, StorageRepresentation::class, $field);
		self::assertSame('{"a":2,"b":1}', $encode(['b' => 1, 'a' => 2]));
		self::assertSame('{"a":2,"b":1}', $encode(new JsonDocument('{"b": 1, "a": 2}')));
		self::assertSame('"{}"', $encode('{}'));
		self::assertSame('null', $encode(new JsonDocument('null')));
		self::assertNull($encode(null));
	}
}
