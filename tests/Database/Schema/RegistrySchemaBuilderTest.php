<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use DateTimeImmutable;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\RegistrySchemaBuilder;
use ON\Data\Database\Schema\SchemaNaming;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Data\ORM\Relation\Planning\HasManyPlanner;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\Fixture\StorageFileFieldType;

final class RegistrySchemaBuilderTest extends TestCase
{
	public function testBuildsSchemaWithImplicitDeduplicatedForeignKeysIndexesAndPrefix(): void
	{
		$definitions = new Definitions();

		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('email', 'string')->maxLength(180)->unique(true)->end()
			->field('tenant_id', 'int')->indexed(true)->end()
			->field('role', 'string')->indexed(true)->end()
			->field('updated_at', DateTimeImmutable::class)->nullable(true)->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->onDelete(ForeignKeyAction::CASCADE)->end()
			->relation('latest_post', FirstOfManyRelation::class)->collection('post')->innerKey('id')->outerKey('user_id')->end()
			->index(['tenant_id', 'role'])
			->unique(['tenant_id', 'email'], 'uq_tenant_email')
			->end();

		$definitions->collection('post')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('title', 'string')->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->end()
			->end();

		$definitions->collection('tag')
			->table('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('slug', 'string')->unique(true)->end()
			->end();

		$definitions->collection('post_tag')
			->table('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->unsigned()->end()
			->field('tag_id', 'int')->unsigned()->end()
			->end();

		$definitions->getCollection('post')
			?->relation('tags', M2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->onDelete(ForeignKeyAction::CASCADE)
			->through('post_tag')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end()
			->end();

		// Audit collection in a separate DB should be excluded by $databases = 'default' and skip cross-DB FK.
		$definitions->collection('audit_log')
			->database('audit')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->belongsTo('actor', 'user')->innerKey('actor_id')->outerKey('id')->end()
			->end();
		$registry = $definitions->build();

		$schema = (new RegistrySchemaBuilder())->build($registry, databases: 'default', tablePrefix: 'app_');

		self::assertSame(['app_users', 'app_posts', 'app_tags', 'app_post_tags'], $schema->tableNames());
		self::assertFalse($schema->hasTable('app_audit_log'));

		$users = $schema->getTable('app_users');
		self::assertNotNull($users);
		self::assertSame(['id'], $users->primaryKey);
		self::assertTrue($users->isSingleAutoIncrementPk('id'));
		self::assertSame(StorageTypeKind::DATETIME, $users->getColumn('updated_at')?->storageType?->kind);
		self::assertCount(5, $users->indexes);

		$posts = $schema->getTable('app_posts');
		self::assertNotNull($posts);
		// Inverse pair (user->hasMany posts + post->belongsTo author) deduplicates into one FK taking CASCADE.
		self::assertCount(1, $posts->foreignKeys);
		self::assertSame('app_users', $posts->foreignKeys[0]->referencedTable);
		self::assertSame(['user_id'], $posts->foreignKeys[0]->columns);
		self::assertSame(['id'], $posts->foreignKeys[0]->referencedColumns);
		self::assertSame(ForeignKeyAction::CASCADE, $posts->foreignKeys[0]->onDelete);
		self::assertSame(ForeignKeyAction::NO_ACTION, $posts->foreignKeys[0]->onUpdate);

		$postTags = $schema->getTable('app_post_tags');
		self::assertNotNull($postTags);
		self::assertCount(2, $postTags->foreignKeys);
		self::assertSame(ForeignKeyAction::CASCADE, $postTags->foreignKeys[0]->onDelete);
		self::assertSame(ForeignKeyAction::CASCADE, $postTags->foreignKeys[1]->onDelete);
	}

	public function testHasManyWithoutPersistencePlannerContributesForeignKey(): void
	{
		$definitions = new Definitions();
		$relation = $definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end()
			->relation('posts', HasManyWithoutPersistencePlanner::class)
			->collection('post')
			->innerKey('id')
			->outerKey('user_id')
			->metadata('query.loader', HasManyLoader::class)
			->metadata('orm.planner', null);
		$definitions->collection('post')
			->field('user_id', 'int')->end();

		self::assertTrue($relation->hasMetadata('orm.planner'));
		self::assertNull($relation->getMetadata('orm.planner'));

		$schema = (new RegistrySchemaBuilder())->build($definitions->build());
		$posts = $schema->getTable('post');
		self::assertNotNull($posts);
		self::assertCount(1, $posts->foreignKeys);
		self::assertSame(['user_id'], $posts->foreignKeys[0]->columns);
		self::assertSame('user', $posts->foreignKeys[0]->referencedTable);
		self::assertSame(['id'], $posts->foreignKeys[0]->referencedColumns);
	}

	#[DataProvider('firstOfManyForeignKeyCases')]
	public function testFirstOfManyDoesNotContributeForeignKey(bool $withBaseRelation): void
	{
		$definitions = new Definitions();
		$user = $definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end();
		$user->relation('latest_post', FirstOfManyRelation::class)
			->collection('post')
			->innerKey('id')
			->outerKey('user_id')
			->metadata('orm.planner', HasManyPlanner::class)
			->foreignKey(! $withBaseRelation);
		if ($withBaseRelation) {
			$user->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->end();
		}
		$definitions->collection('post')
			->field('user_id', 'int')->end();

		$schema = (new RegistrySchemaBuilder())->build($definitions->build());
		$posts = $schema->getTable('post');
		self::assertNotNull($posts);
		self::assertCount($withBaseRelation ? 1 : 0, $posts->foreignKeys);
	}

	/** @return iterable<string, array{bool}> */
	public static function firstOfManyForeignKeyCases(): iterable
	{
		yield 'derived relation alone' => [false];
		yield 'derived relation with base relation' => [true];
	}

	public function testVirtualRelationWithoutTargetCollectionContributesNoForeignKeys(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->field('id', 'int')->end()
			->relation('virtual', CustomRelation::class)
			->metadata('query.loader', HasManyLoader::class)
			->metadata('orm.planner', HasManyPlanner::class);

		$schema = (new RegistrySchemaBuilder())->build($definitions->build());

		self::assertSame([], $schema->getTable('user')?->foreignKeys);
	}

	public function testSupportsCustomStorageTypeProviderAndRawDataType(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(StorageFileFieldType::class);

		$definitions = new Definitions();
		$definitions->collection('documents')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('file_id', 'file')->end()
			->field('legacy_code', 'string')->dataType('CHAR(10)')->end()
			->field('ext_uuid', 'string')->dataType(StorageType::uuid())->end()
			->end();
		$registry = $definitions->build();

		$schema = (new RegistrySchemaBuilder($gateway))->build($registry);
		$docs = $schema->getTable('documents');
		self::assertNotNull($docs);
		self::assertSame(StorageTypeKind::INT, $docs->getColumn('file_id')?->storageType?->kind);
		self::assertNull($docs->getColumn('legacy_code')?->storageType);
		self::assertSame('CHAR(10)', $docs->getColumn('legacy_code')?->rawType);
		self::assertSame(StorageTypeKind::UUID, $docs->getColumn('ext_uuid')?->storageType?->kind);
	}

	public function testForeignKeyOptOutOnOneSideSuppressesInverseForeignKey(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->foreignKey(false)->end()
			->end();
		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->onUpdate('cascade')->end()
			->end();
		$registry = $definitions->build();

		self::assertSame([], $registry->getReferencingForeignKeys('user'));
		$schema = (new RegistrySchemaBuilder())->build($registry);
		self::assertSame([], $schema->getTable('post')?->foreignKeys);
	}

	public function testConflictingInverseForeignKeyActionsThrow(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->onDelete(ForeignKeyAction::CASCADE)->end()
			->end();
		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->onDelete(ForeignKeyAction::SET_NULL)->end()
			->end();
		$registry = $definitions->build();

		$this->expectException(SchemaException::class);
		$this->expectExceptionMessage('Conflicting foreign key onDelete actions');
		(new RegistrySchemaBuilder())->build($registry);
	}

	public function testUnknownFieldTypeThrows(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->field('bad', stdClass::class)->end()->end();
		$registry = $definitions->build();

		$this->expectException(SchemaException::class);
		$this->expectExceptionMessage('Cannot resolve storage type');
		(new RegistrySchemaBuilder())->build($registry);
	}

	public function testSchemaNamingTruncatesLongIdentifiersDeterministically(): void
	{
		$long = SchemaNaming::indexName(
			'very_long_enterprise_resource_allocation_schedule_entries',
			['organization_department_id', 'fiscal_reporting_period_code'],
			true,
		);

		self::assertSame(63, strlen($long));
		self::assertStringStartsWith('uniq_', $long);
		self::assertSame(
			$long,
			SchemaNaming::indexName(
				'very_long_enterprise_resource_allocation_schedule_entries',
				['organization_department_id', 'fiscal_reporting_period_code'],
				true,
			),
		);
	}
}

final class HasManyWithoutPersistencePlanner extends HasManyRelation
{
}
