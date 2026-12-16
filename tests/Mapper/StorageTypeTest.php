<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Field\BackedEnumFieldType;
use ON\Data\Mapper\Field\BigIntFieldType;
use ON\Data\Mapper\Field\BoolFieldType;
use ON\Data\Mapper\Field\DateFieldType;
use ON\Data\Mapper\Field\DateTimeFieldType;
use ON\Data\Mapper\Field\DecimalFieldType;
use ON\Data\Mapper\Field\FloatFieldType;
use ON\Data\Mapper\Field\IntFieldType;
use ON\Data\Mapper\Field\JsonFieldType;
use ON\Data\Mapper\Field\PassthroughFieldType;
use ON\Data\Mapper\Field\StringFieldType;
use ON\Data\Mapper\Field\UrlFieldType;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomFieldType;
use Tests\ON\Data\Fixture\IntStatusEnum;
use Tests\ON\Data\Fixture\StatusEnum;
use Tests\ON\Data\Fixture\StorageFileFieldType;

final class StorageTypeTest extends TestCase
{
	public function testConstructorsModifiersAndEquality(): void
	{
		$int = StorageType::int();
		self::assertSame(StorageTypeKind::INT, $int->kind);
		self::assertFalse($int->unsigned);
		self::assertTrue($int->withUnsigned()->unsigned);
		self::assertTrue($int->withUnsigned()->equals(StorageType::int(unsigned: true)));
		self::assertFalse($int->equals(StorageType::bigint()));

		$string = StorageType::string(120)->withLength(64);
		self::assertSame(StorageTypeKind::STRING, $string->kind);
		self::assertSame(64, $string->length);

		$decimal = StorageType::decimal()->withPrecision(12)->withScale(4)->withUnsigned();
		self::assertSame(StorageTypeKind::DECIMAL, $decimal->kind);
		self::assertSame(12, $decimal->precision);
		self::assertSame(4, $decimal->scale);
		self::assertTrue($decimal->unsigned);

		self::assertSame(StorageTypeKind::FLOAT, StorageType::float()->kind);
		self::assertSame(StorageTypeKind::BOOL, StorageType::bool()->kind);
		self::assertSame(StorageTypeKind::TEXT, StorageType::text()->kind);
		self::assertSame(32, StorageType::binary(32)->length);
		self::assertSame(StorageTypeKind::DATE, StorageType::date()->kind);
		self::assertSame(6, StorageType::datetime(6)->precision);
		self::assertSame(3, StorageType::time(3)->precision);
		self::assertSame(StorageTypeKind::JSON, StorageType::json()->kind);
		self::assertSame(StorageTypeKind::UUID, StorageType::uuid()->kind);
	}

	/**
	 * @return iterable<string, array{callable(): StorageType, string}>
	 */
	public static function invalidStorageTypes(): iterable
	{
		yield 'zero length' => [
			static fn (): StorageType => StorageType::string(0),
			'Storage type length must be at least 1.',
		];
		yield 'negative precision' => [
			static fn (): StorageType => StorageType::datetime(-1),
			'Storage type precision must be non-negative.',
		];
		yield 'negative scale' => [
			static fn (): StorageType => StorageType::decimal(10, -1),
			'Storage type scale must be non-negative.',
		];
		yield 'scale without precision' => [
			static fn (): StorageType => StorageType::decimal(null, 2),
			'Storage type scale requires a precision.',
		];
		yield 'scale exceeding precision' => [
			static fn (): StorageType => StorageType::decimal(4, 5),
			'Storage type scale cannot exceed precision.',
		];
		yield 'zero decimal precision' => [
			static fn (): StorageType => StorageType::decimal(0),
			'Decimal precision must be at least 1.',
		];
	}

	/**
	 * @param callable(): StorageType $factory
	 */
	#[DataProvider('invalidStorageTypes')]
	public function testValidationRejectsInvalidParameters(callable $factory, string $expectedMessage): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage($expectedMessage);
		$factory();
	}

	/**
	 * @return iterable<string, array{string, ?int, StorageType}>
	 */
	public static function builtinFieldTypeCases(): iterable
	{
		yield 'int alias' => ['int', null, StorageType::int()];
		yield 'int class' => [IntFieldType::class, null, StorageType::int()];
		yield 'bigint alias' => ['bigint', null, StorageType::bigint()];
		yield 'bigint class' => [BigIntFieldType::class, null, StorageType::bigint()];
		yield 'float alias' => ['float', null, StorageType::float()];
		yield 'float class' => [FloatFieldType::class, null, StorageType::float()];
		yield 'decimal alias' => ['decimal', null, StorageType::decimal()];
		yield 'decimal class' => [DecimalFieldType::class, null, StorageType::decimal()];
		yield 'bool alias' => ['bool', null, StorageType::bool()];
		yield 'bool class' => [BoolFieldType::class, null, StorageType::bool()];
		yield 'string default length' => ['string', null, StorageType::string(255)];
		yield 'string custom length' => [StringFieldType::class, 64, StorageType::string(64)];
		yield 'url default length' => ['url', null, StorageType::string(255)];
		yield 'url custom length' => [UrlFieldType::class, 512, StorageType::string(512)];
		yield 'text alias' => ['text', null, StorageType::text()];
		yield 'passthrough class' => [PassthroughFieldType::class, null, StorageType::text()];
		yield 'date alias' => ['date', null, StorageType::date()];
		yield 'date class' => [DateFieldType::class, null, StorageType::date()];
		yield 'datetime alias' => ['datetime', null, StorageType::datetime()];
		yield 'datetime class' => [DateTimeFieldType::class, null, StorageType::datetime()];
		yield 'json alias' => ['json', null, StorageType::json()];
		yield 'json class' => [JsonFieldType::class, null, StorageType::json()];
		yield 'int-backed enum' => [IntStatusEnum::class, null, StorageType::int()];
		yield 'string-backed enum' => [StatusEnum::class, 40, StorageType::string(40)];
		yield 'backed-enum alias' => [BackedEnumFieldType::class, null, StorageType::string(255)];
	}

	#[DataProvider('builtinFieldTypeCases')]
	public function testConversionGatewayResolvesBuiltinFieldStorageTypes(
		string $fieldType,
		?int $maxLength,
		StorageType $expected,
	): void {
		$definitions = new Definitions();
		$field = $definitions->collection('items')->field('value', $fieldType);
		if ($maxLength !== null) {
			$field->maxLength($maxLength);
		}
		$builtField = $definitions->build()->getCollection('items')->getField('value');

		$gateway = ConversionGateway::createDefault();
		$resolved = $gateway->resolveStorageType($builtField);

		self::assertNotNull($resolved);
		self::assertTrue($expected->equals($resolved));
	}

	public function testExplicitColumnDeclarationKeepsTheDecimalHandlerDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('payments')->field('amount', 'decimal')->dataType('TEXT');
		$field = $definitions->build()->getCollection('payments')->getField('amount');

		$type = ConversionGateway::createDefault()->resolveStorageType($field);

		self::assertEquals(StorageType::decimal(), $type);
		self::assertSame('TEXT', $field->getDataType());
	}

	public function testConversionGatewayResolvesCustomAndUnannotatedFieldTypes(): void
	{
		$definitions = new Definitions();
		$collection = $definitions->collection('documents');
		$collection->field('attachment', 'file');
		$collection->field('thumbnail', StorageFileFieldType::class);
		$collection->field('code', 'custom');
		$collection->field('code_cls', CustomFieldType::class);
		$collection->field('raw', 'varchar(32)');
		$built = $definitions->build()->getCollection('documents');
		$fileAlias = $built->getField('attachment');
		$fileClass = $built->getField('thumbnail');
		$customWithoutProvider = $built->getField('code');
		$customClassWithoutProvider = $built->getField('code_cls');
		$unregistered = $built->getField('raw');

		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()
			->register(StorageFileFieldType::class)
			->register(CustomFieldType::class);

		self::assertTrue(StorageType::int()->equals($gateway->resolveStorageType($fileAlias)));
		self::assertTrue(StorageType::int()->equals($gateway->resolveStorageType($fileClass)));
		self::assertNull($gateway->resolveStorageType($customWithoutProvider));
		self::assertNull($gateway->resolveStorageType($customClassWithoutProvider));
		self::assertNull($gateway->resolveStorageType($unregistered));
	}
}
