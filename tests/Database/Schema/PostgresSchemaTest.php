<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Diff\AddColumn;
use ON\Data\Database\Schema\Diff\AddIndex;
use ON\Data\Database\Schema\Diff\AlterColumn;
use ON\Data\Database\Schema\Diff\CreateTable;
use ON\Data\Database\Schema\Diff\SchemaComparator;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\RegistrySchemaBuilder;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Sql\Dialect\PostgresDialect;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PostgresSchemaTest extends TestCase
{
	public function testIntrospectionAndDiffReconcileSchemasQualifiedNamesIdentityAndTypes(): void
	{
		$connection = new class () implements ConnectionInterface {
			public function family(): DatabaseFamily
			{
				return DatabaseFamily::PostgreSQL;
			}

			public function nativeDriver(): mixed
			{
				return null;
			}

			public function isInTransaction(): ?bool
			{
				return false;
			}

			public function tablePrefix(): string
			{
				return '';
			}

			public function fetchAll(string $sql, array $params = []): array
			{
				if (str_contains($sql, 'FROM pg_catalog.pg_class c')) {
					return [
						['table_oid' => 101, 'table_schema' => 'public', 'table_name' => 'users'],
						['table_oid' => 102, 'table_schema' => 'audit', 'table_name' => 'events'],
					];
				}

				if (str_contains($sql, 'FROM pg_catalog.pg_attribute a')) {
					return [
						[
							'table_oid' => 101,
							'column_name' => 'id',
							'formatted_type' => 'integer',
							'is_nullable' => false,
							'attidentity' => '',
							'column_default' => "nextval('users_id_seq'::regclass)",
						],
						[
							'table_oid' => 101,
							'column_name' => 'email',
							'formatted_type' => 'character varying(180)',
							'is_nullable' => false,
							'attidentity' => '',
							'column_default' => null,
						],
						[
							'table_oid' => 101,
							'column_name' => 'status',
							'formatted_type' => 'character varying(255)',
							'is_nullable' => false,
							'attidentity' => '',
							'column_default' => "'active'::character varying",
						],
						[
							'table_oid' => 101,
							'column_name' => 'payload',
							'formatted_type' => 'jsonb',
							'is_nullable' => true,
							'attidentity' => '',
							'column_default' => null,
						],
						[
							'table_oid' => 102,
							'column_name' => 'id',
							'formatted_type' => 'uuid',
							'is_nullable' => false,
							'attidentity' => '',
							'column_default' => null,
						],
						[
							'table_oid' => 102,
							'column_name' => 'user_id',
							'formatted_type' => 'integer',
							'is_nullable' => false,
							'attidentity' => '',
							'column_default' => null,
						],
						[
							'table_oid' => 102,
							'column_name' => 'created_at',
							'formatted_type' => 'timestamp without time zone',
							'is_nullable' => false,
							'attidentity' => '',
							'column_default' => 'CURRENT_TIMESTAMP',
						],
					];
				}

				if (str_contains($sql, 'FROM pg_catalog.pg_index i')) {
					return [
						['table_oid' => 101, 'index_name' => 'users_pkey', 'is_primary' => true, 'is_unique' => true, 'column_name' => 'id', 'seq' => 1],
						['table_oid' => 101, 'index_name' => 'users_email_key', 'is_primary' => false, 'is_unique' => true, 'column_name' => 'email', 'seq' => 1],
						['table_oid' => 102, 'index_name' => 'events_pkey', 'is_primary' => true, 'is_unique' => true, 'column_name' => 'id', 'seq' => 1],
					];
				}

				if (str_contains($sql, 'FROM pg_catalog.pg_constraint pk')) {
					return [
						['table_oid' => 101, 'constraint_name' => 'pk_users_custom'],
						['table_oid' => 102, 'constraint_name' => 'events_pkey'],
					];
				}

				if (str_contains($sql, 'FROM pg_catalog.pg_constraint c')) {
					return [
						[
							'table_oid' => 102,
							'constraint_name' => 'events_user_id_fkey',
							'referenced_schema' => 'public',
							'referenced_table' => 'users',
							'delete_rule' => 'c',
							'update_rule' => 'a',
							'column_name' => 'user_id',
							'referenced_column' => 'id',
							'seq' => 1,
						],
					];
				}

				throw new RuntimeException('Unexpected SQL: ' . $sql);
			}

			public function fetchOne(string $sql, array $params = []): ?array
			{
				if (str_contains($sql, 'current_schema()')) {
					return ['schema_name' => 'public'];
				}

				return null;
			}

			public function iterate(string $sql, array $params = []): iterable
			{
				return [];
			}

			public function execute(string $sql, array $params = []): int
			{
				return 0;
			}

			public function lastInsertId(?string $sequence = null): string|false
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				return $callback();
			}
		};

		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->maxLength(180)->unique(true)->end()
			->field('status', 'string')->default('active')->end()
			->field('payload', 'json')->nullable(true)->end()
			->end();

		$definitions->collection('event')
			->table('audit.events')
			->primaryKey('id')
			->field('id', 'string')->dataType(StorageType::uuid())->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->belongsTo('user', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->onDelete(ForeignKeyAction::CASCADE)->end()
			->end();
		$registry = $definitions->build();

		$diff = (new SchemaSynchronizer())->diff($registry, $connection);
		self::assertTrue($diff->isEmpty());
	}

	public function testCompilesPostgresCreateAlterAndTransactions(): void
	{
		$dialect = new PostgresDialect();
		$compiler = DdlCompilerFactory::forDialect($dialect);
		$builder = new RegistrySchemaBuilder();

		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->maxLength(100)->nullable(false)->end()
			->end();
		$v1 = $definitions->build();

		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->maxLength(255)->nullable(true)->default('anon')->end()
			->field('active', 'bool')->default(true)->indexed(true)->end()
			->end();
		$definitions->collection('event')
			->table('audit.events')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->belongsTo('user', 'user')->innerKey('user_id')->outerKey('id')->onDelete(ForeignKeyAction::SET_NULL)->end()
			->end();
		$v2 = $definitions->build();

		$s1 = $builder->build($v1);
		$s2 = $builder->build($v2);

		$createPlan = $compiler->compile(new SchemaDiff(
			[new CreateTable($s2->getTable('users')), new CreateTable($s2->getTable('audit.events'))],
			new DatabaseSchema(),
			$s2,
		));

		self::assertStringContainsString('"id" INTEGER GENERATED BY DEFAULT AS IDENTITY NOT NULL', $createPlan->sqlStatements()[0]);
		self::assertStringContainsString('DEFAULT TRUE', $createPlan->sqlStatements()[0]);
		self::assertStringContainsString('CREATE INDEX "idx_users_active" ON "users" ("active")', $createPlan->sqlStatements()[1]);
		self::assertStringContainsString('CREATE TABLE "audit"."events"', $createPlan->sqlStatements()[2]);

		$alterDiff = (new SchemaComparator())->compare($s1, $s2, $dialect);
		$alterPlan = $compiler->compile($alterDiff);
		$sql = $alterPlan->sqlStatements();

		self::assertContains('ALTER TABLE "users" ALTER COLUMN "name" TYPE VARCHAR(255)', $sql);
		self::assertContains("ALTER TABLE \"users\" ALTER COLUMN \"name\" SET DEFAULT 'anon'", $sql);
		self::assertContains('ALTER TABLE "users" ALTER COLUMN "name" DROP NOT NULL', $sql);
		self::assertContains('ALTER TABLE "users" ADD COLUMN "active" BOOLEAN NOT NULL DEFAULT TRUE', $sql);
		self::assertContains('CREATE INDEX "idx_users_active" ON "users" ("active")', $sql);

		// Also assert AlterColumn + AddColumn + AddIndex + CreateTable classes matched in order.
		$ops = $alterDiff->operations;
		self::assertInstanceOf(AlterColumn::class, $ops[0]);
		self::assertInstanceOf(AddColumn::class, $ops[1]);
		self::assertInstanceOf(AddIndex::class, $ops[2]);
		self::assertInstanceOf(IndexSchema::class, $ops[2]->index);
		self::assertInstanceOf(CreateTable::class, $ops[3]);
	}

	public function testCompilesCustomPrimaryKeyDropConstraintAndExplicitUsingCasts(): void
	{
		$dialect = new PostgresDialect();
		$compiler = DdlCompilerFactory::forDialect($dialect);

		$from = new DatabaseSchema([
			'users' => new TableSchema(
				name: 'users',
				columns: [
					'id' => new ColumnSchema('id', StorageType::int()),
					'code' => new ColumnSchema('code', StorageType::string(20)),
					'flag' => new ColumnSchema('flag', StorageType::bool()),
				],
				primaryKey: ['id'],
				primaryKeyConstraintName: 'custom_users_pk',
			),
		]);
		$to = new DatabaseSchema([
			'users' => new TableSchema(
				name: 'users',
				columns: [
					'id' => new ColumnSchema('id', StorageType::int()),
					'code' => new ColumnSchema('code', StorageType::int()),
					'flag' => new ColumnSchema('flag', StorageType::int()),
				],
				primaryKey: ['id', 'code'],
			),
		]);

		$diff = (new SchemaComparator())->compare($from, $to, $dialect);
		$sql = $compiler->compile($diff)->sqlStatements();

		self::assertContains('ALTER TABLE "users" DROP CONSTRAINT "custom_users_pk"', $sql);
		self::assertContains('ALTER TABLE "users" ALTER COLUMN "code" TYPE INTEGER USING "code"::INTEGER', $sql);
		self::assertContains('ALTER TABLE "users" ALTER COLUMN "flag" TYPE INTEGER USING "flag"::INTEGER', $sql);
		self::assertContains('ALTER TABLE "users" ADD PRIMARY KEY ("id", "code")', $sql);
	}
}
