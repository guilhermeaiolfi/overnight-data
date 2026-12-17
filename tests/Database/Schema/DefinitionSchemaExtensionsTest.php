<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use PHPUnit\Framework\TestCase;

final class DefinitionSchemaExtensionsTest extends TestCase
{
	public function testDefinitionExtensionsAreArraySerializableAcrossVarExport(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('email', 'string')->maxLength(160)->unique(true)->end()
			->field('balance', 'decimal')->decimal(12, 4)->unsigned()->default('0.0000')->end()
			->field('note', 'string')->default(null)->nullable(true)->end()
			->field('external_id', 'string')->dataType(StorageType::uuid())->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->index(['email', 'external_id'])
			->unique(['external_id', 'email'], 'uq_users_ext_email')
			->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->belongsTo('author', 'users')
				->innerKey('author_id')
				->outerKey('id')
				->onDelete(ForeignKeyAction::CASCADE)
				->onUpdate('restrict')
				->end()
			->end();
		$registry = $definitions->build();

		$exported = $registry->toArray();
		$restoredCode = var_export($exported, true);
		/** @var array<string, mixed> $rehydratedData */
		$rehydratedData = eval('return ' . $restoredCode . ';');
		$restored = Registry::fromArray($rehydratedData);

		$users = $restored->getCollection('users');
		self::assertNotNull($users);

		$balance = $users->getField('balance');
		self::assertNotNull($balance);
		self::assertSame(12, $balance->getNumericPrecision());
		self::assertSame(4, $balance->getNumericScale());
		self::assertTrue($balance->isUnsigned());
		self::assertTrue($balance->hasDefault());
		self::assertSame('0.0000', $balance->getDefault());

		$note = $users->getField('note');
		self::assertNotNull($note);
		self::assertTrue($note->hasDefault());
		self::assertNull($note->getDefault());

		$externalId = $users->getField('external_id');
		self::assertNotNull($externalId);
		self::assertInstanceOf(StorageType::class, $externalId->getDataType());
		self::assertSame(StorageTypeKind::UUID, $externalId->getDataType()->kind);

		$createdAt = $users->getField('created_at');
		self::assertNotNull($createdAt);
		self::assertInstanceOf(SqlDefault::class, $createdAt->getDefault());
		self::assertSame('CURRENT_TIMESTAMP', $createdAt->getDefault()->expression);

		self::assertSame([
			['name' => null, 'fields' => ['email', 'external_id'], 'unique' => false],
			['name' => 'uq_users_ext_email', 'fields' => ['external_id', 'email'], 'unique' => true],
		], $users->getIndexes());

		$posts = $restored->getCollection('posts');
		self::assertNotNull($posts);
		$authorId = $posts->getField('author_id');
		self::assertNotNull($authorId);
		self::assertTrue($authorId->isUnsigned());

		$authorRel = $posts->getRelation('author');
		self::assertNotNull($authorRel);
		self::assertTrue($authorRel->hasForeignKey());
		self::assertSame(ForeignKeyAction::CASCADE, $authorRel->getOnDelete());
		self::assertSame(ForeignKeyAction::RESTRICT, $authorRel->getOnUpdate());

		$gateway = ConversionGateway::createDefault();
		$balanceStorage = $gateway->resolveStorageType($balance);
		self::assertNotNull($balanceStorage);
		self::assertTrue(StorageType::decimal(12, 4, true)->equals($balanceStorage));

		$idStorage = $gateway->resolveStorageType($users->getField('id'));
		self::assertNotNull($idStorage);
		self::assertTrue(StorageType::int(true)->equals($idStorage));
	}

	public function testSqlDefaultAndForeignKeyActionFactories(): void
	{
		self::assertSame('CURRENT_DATE', SqlDefault::currentDate()->expression);
		self::assertSame('CURRENT_TIME', SqlDefault::currentTime()->expression);
		self::assertTrue(SqlDefault::raw('current_timestamp')->equals(SqlDefault::currentTimestamp()));

		self::assertSame(ForeignKeyAction::SET_NULL, ForeignKeyAction::fromString('set_null'));
		self::assertSame(ForeignKeyAction::NO_ACTION, ForeignKeyAction::fromString(' no-action '));
		self::assertSame(ForeignKeyAction::SET_DEFAULT, ForeignKeyAction::fromString('SET DEFAULT'));
	}

	public function testRejectsEmptySqlDefault(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new SqlDefault('   ');
	}

	public function testRejectsInvalidDecimalScaleGreaterThanPrecision(): void
	{
		$field = (new Definitions())->collection('items')->field('price', 'decimal');

		$this->expectException(InvalidArgumentException::class);
		$field->decimal(4, 5);
	}

	public function testRejectsInvalidForeignKeyAction(): void
	{
		$definitions = new Definitions();
		$definitions->collection('a')->primaryKey('id')->field('id', 'int')->end()->end();
		$relation = $definitions->collection('b')->belongsTo('a', 'a');

		$this->expectException(InvalidArgumentException::class);
		$relation->onDelete('EXPLODE');
	}

	public function testRejectsDuplicateFieldsInCompositeIndex(): void
	{
		$collection = (new Definitions())->collection('items')->field('a', 'int')->end();

		$this->expectException(InvalidArgumentException::class);
		$collection->index(['a', 'a']);
	}

	public function testM2MRelationSupportsForeignKeyOptOutAndActions(): void
	{
		$definitions = new Definitions();
		$definitions->collection('post')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('tag')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('post_tag')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$definitions->getCollection('post')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->foreignKey(false)
			->onDelete(ForeignKeyAction::CASCADE)
			->through('post_tag')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$rel = $registry->getCollection('post')?->getRelation('tags');

		self::assertNotNull($rel);
		self::assertFalse($rel->hasForeignKey());
		self::assertSame(ForeignKeyAction::CASCADE, $rel->getOnDelete());
	}
}
