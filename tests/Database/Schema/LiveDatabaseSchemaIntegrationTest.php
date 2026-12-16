<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Schema\Builder\AlterTableBuilder;
use ON\Data\Database\Schema\Builder\SchemaBuilder;
use ON\Data\Database\Schema\Builder\TableBuilder;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Mapper\StorageType;
use PHPUnit\Framework\TestCase;

final class LiveDatabaseSchemaIntegrationTest extends TestCase
{
	public function testMysqlLivePushIdempotencyAlterAndBuilders(): void
	{
		$connection = $this->connectOrSkip('ON_TEST_MYSQL_DSN', 'ON_TEST_MYSQL_USER', 'ON_TEST_MYSQL_PASS');
		self::assertSame(DatabaseFamily::MySQL, $connection->family());
		$this->runLiveSuite($connection);
	}

	public function testMariaDbLivePushIdempotencyAlterAndBuilders(): void
	{
		$connection = $this->connectOrSkip('ON_TEST_MARIADB_DSN', 'ON_TEST_MARIADB_USER', 'ON_TEST_MARIADB_PASS');
		self::assertSame(DatabaseFamily::MariaDB, $connection->family());
		$this->runLiveSuite($connection);
	}

	public function testPostgresLivePushIdempotencyAlterAndBuilders(): void
	{
		$connection = $this->connectOrSkip('ON_TEST_PGSQL_DSN', 'ON_TEST_PGSQL_USER', 'ON_TEST_PGSQL_PASS');
		self::assertSame(DatabaseFamily::PostgreSQL, $connection->family());
		$this->runLiveSuite($connection);
	}

	private function runLiveSuite(PdoConnection $connection): void
	{
		$synchronizer = new SchemaSynchronizer();
		$tables = ['on_live_post_tag', 'on_live_posts', 'on_live_tags', 'on_live_users', 'on_live_audit'];

		$this->dropTablesIfExist($connection, $tables);

		try {
			// 1. Initial push across rich Registry types, indexes, composite PKs, FKs, and SqlDefault.
			$v1 = $this->buildV1Registry();
			$push1 = $synchronizer->push($v1, $connection);
			self::assertTrue($push1->applied);
			self::assertFalse($push1->isEmpty());

			// Immediate second diff MUST be empty (zero false drift).
			$drift1 = $synchronizer->diff($v1, $connection);
			self::assertSame(
				[],
				array_map(static fn ($op): string => $op->describe(), $drift1->operations),
				sprintf('Expected zero drift after initial push on %s.', $connection->family()->value),
			);

			// 2. Non-destructive evolution: add column, widen string/decimal, int->bigint, add composite index.
			$v2 = $this->buildV2Registry();
			$push2 = $synchronizer->push($v2, $connection);
			self::assertTrue($push2->applied);

			$drift2 = $synchronizer->diff($v2, $connection);
			self::assertSame(
				[],
				array_map(static fn ($op): string => $op->describe(), $drift2->operations),
				sprintf('Expected zero drift after non-destructive alter on %s.', $connection->family()->value),
			);

			// 3. Destructive evolution + portable SchemaBuilder.
			$v3 = $this->buildV3Registry();
			$push3 = $synchronizer->push($v3, $connection, acceptDataLoss: true);
			self::assertTrue($push3->applied);

			$drift3 = $synchronizer->diff($v3, $connection);
			self::assertSame(
				[],
				array_map(static fn ($op): string => $op->describe(), $drift3->operations),
				sprintf('Expected zero drift after destructive alter on %s.', $connection->family()->value),
			);

			// 4. Portable SchemaBuilder createTable / alterTable (including type conversion & PK swap) / dropTable.
			$builder = new SchemaBuilder($connection);
			$builder->createTable('on_live_audit', static function (TableBuilder $table): void {
				$table->id();
				$table->string('event_code', 32)->unique();
				$table->string('legacy_ref', 20);
				$table->decimal('amount', 8, 2)->default('1.50');
			});
			self::assertTrue($builder->hasTable('on_live_audit'));

			$connection->execute("INSERT INTO on_live_audit (event_code, legacy_ref) VALUES ('login', '42')");

			$builder->alterTable('on_live_audit', static function (AlterTableBuilder $table): void {
				$table->alterColumn('legacy_ref', StorageType::int())->nullable(false);
				$table->changePrimaryKey(['event_code', 'id']);
				$table->addColumn('processed', StorageType::bool())->default(false);
			});

			$row = $connection->fetchOne('SELECT legacy_ref, processed FROM on_live_audit');
			self::assertNotNull($row);
			self::assertSame(42, (int) $row['legacy_ref']);

			$builder->dropTable('on_live_audit');
			self::assertFalse($builder->hasTable('on_live_audit'));
		} finally {
			$this->dropTablesIfExist($connection, $tables);
		}
	}

	private function buildV1Registry(): Registry
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->table('on_live_users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->maxLength(180)->unique(true)->end()
			->field('bio', 'string')->nullable(true)->end()
			->field('active', 'bool')->default(true)->end()
			->field('balance', 'decimal')->decimal(10, 2)->default('0.00')->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->end();

		$definitions->collection('tag')
			->table('on_live_tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('slug', 'string')->maxLength(64)->unique(true)->end()
			->end();

		$definitions->collection('post')
			->table('on_live_posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(120)->end()
			->field('body', 'text')->nullable(true)->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->onDelete(ForeignKeyAction::CASCADE)->end()
			->relation('tags', M2MRelation::class)
				->collection('tag')
				->innerKey('id')->outerKey('id')
				->through('post_tag')
					->innerKey('post_id')->outerKey('tag_id')
					->end()
				->end()
			->end();

		$definitions->collection('post_tag')
			->table('on_live_post_tag')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$registry = $definitions->build();

		return $registry;
	}

	private function buildV2Registry(): Registry
	{
		$registry = $this->buildV1Registry();
		$registry->getCollection('user')
			?->field('id', 'bigint')->autoIncrement(true)->end()
			->field('email', 'string')->maxLength(255)->unique(true)->end()
			->field('balance', 'decimal')->decimal(12, 4)->default('0.00')->end()
			->field('role', 'string')->maxLength(32)->default('member')->end()
			->index(['role', 'active'])
			->end();

		$registry->getCollection('post')
			?->field('title', 'string')->maxLength(255)->end()
			->end();

		return $registry;
	}

	private function buildV3Registry(): Registry
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->table('on_live_users')
			->primaryKey('id')
			->field('id', 'bigint')->autoIncrement(true)->end()
			->field('email', 'string')->maxLength(255)->unique(true)->end()
			->field('active', 'bool')->default(true)->end()
			->field('balance', 'decimal')->decimal(12, 4)->default('0.00')->end()
			->field('role', 'string')->maxLength(32)->default('member')->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->end();

		$definitions->collection('tag')
			->table('on_live_tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('slug', 'string')->maxLength(64)->unique(true)->end()
			->end();

		$definitions->collection('post')
			->table('on_live_posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->maxLength(100)->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(true)->onDelete(ForeignKeyAction::SET_NULL)->end()
			->end();
		$registry = $definitions->build();

		$registry->getCollection('post')
			?->getField('user_id')?->type('bigint');

		return $registry;
	}

	private function connectOrSkip(string $dsnEnv, string $userEnv, string $passEnv): PdoConnection
	{
		$dsn = getenv($dsnEnv);
		if (! is_string($dsn) || trim($dsn) === '') {
			self::markTestSkipped(sprintf('Set %s to run live integration tests.', $dsnEnv));
		}

		$user = getenv($userEnv);
		$pass = getenv($passEnv);

		return PdoConnection::connect(new ConnectionConfig(
			dsn: $dsn,
			username: is_string($user) ? $user : null,
			password: is_string($pass) ? $pass : null,
		));
	}

	/**
	 * @param list<string> $tables
	 */
	private function dropTablesIfExist(PdoConnection $connection, array $tables): void
	{
		$cascade = $connection->family() === DatabaseFamily::PostgreSQL ? ' CASCADE' : '';
		if ($connection->family() === DatabaseFamily::MySQL || $connection->family() === DatabaseFamily::MariaDB) {
			$connection->execute('SET FOREIGN_KEY_CHECKS = 0');
		}

		try {
			foreach ($tables as $table) {
				$connection->execute(sprintf('DROP TABLE IF EXISTS %s%s', $table, $cascade));
			}
		} finally {
			if ($connection->family() === DatabaseFamily::MySQL || $connection->family() === DatabaseFamily::MariaDB) {
				$connection->execute('SET FOREIGN_KEY_CHECKS = 1');
			}
		}
	}
}
