<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\BooleanDisplay;
use ON\Data\Definition\Display\MutableBooleanDisplay;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Mapper\StorageType;
use PHPUnit\Framework\TestCase;

final class FieldAndMapTest extends TestCase
{
	public function testFieldSupportsCurrentSettersGettersAndTraits(): void
	{
		$collection = (new Definitions())
			->collection('users')
			->primaryKey('email');

		$field = $collection
			->field('email')
			->alias('mail')
			->type('string')
			->column('user_email')
			->required(true)
			->searchable()
			->sensible(true)
			->default('guest@example.com', false)
			->setGeneratedFromRelation('profile')
			->validation('required|email', ['required' => 'Email is required'])
			->description('Primary email')
			->typecast('trim')
			->filterable(false)
			->autoIncrement(true)
			->nullable(true)
			->unique(true)
			->indexed(true)
			->numericPrecision(4)
			->numericScale(2)
			->unsigned()
			->dataType('varchar')
			->defaultValue('fallback')
			->maxLength(320);

		$field->extend(MutableUiDefinitionPlugin::class)
			->display(MutableBooleanDisplay::class)->type('boolean')->labelOn('Yes')->end()
			->interface(MutableTextareaInterface::class)->limit(500)->end();
		$field->metadata('group', 'identity');

		$ui = $field->getPlugin(UiDefinitionPlugin::class);

		self::assertSame('email', $field->getName());
		self::assertSame('mail', $field->getAlias());
		self::assertSame('string', $field->getType());
		self::assertSame('user_email', $field->getColumn());
		self::assertTrue($field->isRequired());
		self::assertTrue($field->isSearchable());
		self::assertTrue($field->getSensible());
		self::assertTrue($field->isHidden());
		self::assertTrue($field->hasDefault());
		self::assertSame('fallback', $field->getDefault());
		self::assertFalse($field->castDefault());
		self::assertSame('fallback', $field->getDefaultValue());
		self::assertSame('profile', $field->getGeneratedFromRelation());
		self::assertSame('required|email', $field->getValidation());
		self::assertSame(['required' => 'Email is required'], $field->getValidationMessages());
		self::assertSame('Primary email', $field->getDescription());
		self::assertTrue($field->hasTypecast());
		self::assertSame('trim', $field->getTypecast());
		self::assertTrue($field->isPrimaryKey());
		self::assertFalse($field->isFilterable());
		self::assertTrue($field->isAutoIncrement());
		self::assertTrue($field->isNullable());
		self::assertTrue($field->isUnique());
		self::assertTrue($field->isIndexed());
		self::assertSame(4, $field->getNumericPrecision());
		self::assertSame(2, $field->getNumericScale());
		self::assertTrue($field->isUnsigned());
		self::assertSame('varchar', $field->getDataType());
		self::assertSame(320, $field->getMaxLength());
		self::assertSame('identity', $field->metadata('group'));
		self::assertInstanceOf(BooleanDisplay::class, $ui?->getDisplay());
		self::assertInstanceOf(TextareaInterface::class, $ui?->getInterface());

		$price = $collection->field('price', 'decimal')->decimal(12, 4);
		self::assertSame(12, $price->getNumericPrecision());
		self::assertSame(4, $price->getNumericScale());

		$createdAt = $collection->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp());
		self::assertTrue($createdAt->hasDefault());
		self::assertInstanceOf(SqlDefault::class, $createdAt->getDefault());
		self::assertSame('CURRENT_TIMESTAMP', $createdAt->getDefault()->expression);

		$code = $collection->field('code', 'string')->dataType(StorageType::uuid());
		self::assertInstanceOf(StorageType::class, $code->getDataType());
		self::assertTrue(StorageType::uuid()->equals($code->getDataType()));

		$unset = $collection->field('plain', 'int');
		self::assertNull($unset->getNumericPrecision());
		self::assertNull($unset->getNumericScale());
		self::assertFalse($unset->isUnsigned());
		self::assertFalse($unset->hasDefault());
		self::assertNull($unset->getDefault());
	}

	public function testMissingFieldTypeThrowsCurrentException(): void
	{
		$field = (new Definitions())->collection('users')->field('email');

		$this->expectException(FieldException::class);
		$this->expectExceptionMessage('Field(email) type must be set in definition: users');
		$field->getType();
	}

	public function testFieldMapPreservesInsertionOrderAndCachedIdentity(): void
	{
		$collection = (new Definitions())->collection('users');
		$id = $collection->field('id', 'int')->column('user_id');
		$name = $collection->field('name', 'string');
		$map = $collection->getFields();

		self::assertCount(2, $map);
		self::assertTrue($map->has('id'));
		self::assertSame($id, $map->get('id'));
		self::assertSame(['user_id', 'name'], $map->getColumnNames());
		self::assertSame(['id' => 'user_id', 'name' => 'name'], $map->getFieldNameColumnNameMap());
		self::assertSame(['id', 'name'], $map->getNames());
		self::assertTrue($map->hasColumn('user_id'));
		self::assertSame('id', $map->getKeyByColumnName('user_id'));
		self::assertSame($id, $map->getByColumnName('user_id'));
		self::assertSame(['id', 'name'], array_keys(iterator_to_array($map)));
		self::assertSame($id, $collection->field('id'));
	}
}
