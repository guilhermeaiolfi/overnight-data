<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Schema\Blueprint\SchemaBuilder;
use ON\Data\Database\Schema\Blueprint\TableAlterBlueprint;
use ON\Data\Database\Schema\Blueprint\TableBlueprint;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Diff\CreateTable;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Data\Database\Sql\Dialect\MySqlDialect;
use ON\Data\Database\Sql\Dialect\PostgresDialect;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;
use PHPUnit\Framework\TestCase;

final class SchemaBlueprintTest extends TestCase
{
	public function testPortableSchemaBuilderExecutesCreateAlterRebuildAndDropOnSqlite(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:', tablePrefix: 'app_'));
		$connection->execute('PRAGMA foreign_keys = ON');
		$schema = new SchemaBuilder($connection);

		$schema->createTable('users', static function (TableBlueprint $table): void {
			$table->id();
			$table->string('email', 180)->unique();
			$table->string('legacy_note')->nullable();
			$table->decimal('balance', 10, 2)->default('0.00');
			$table->datetime('created_at')->default(SqlDefault::currentTimestamp());
		});

		$schema->createTable('posts', static function (TableBlueprint $table): void {
			$table->id();
			$table->int('user_id');
			$table->string('title', 200);
			$table->index(['user_id', 'title'], 'idx_posts_user_title');
			$table->foreignKey('user_id', 'users', 'id', onDelete: ForeignKeyAction::CASCADE);
		});

		self::assertTrue($schema->hasTable('users'));
		self::assertTrue($schema->hasTable('posts'));

		$connection->execute("INSERT INTO app_users (email, balance) VALUES ('ada@example.com', '12.50')");
		$userId = (int) $connection->lastInsertId();
		$connection->execute('INSERT INTO app_posts (user_id, title) VALUES (?, ?)', [$userId, 'Hello']);

		// Alter table inside an already FK-disabled transaction (simulating MigrationRunner).
		$connection->execute('PRAGMA foreign_keys = OFF');
		$connection->transaction(static function () use ($schema): void {
			$schema->alterTable('users', static function (TableAlterBlueprint $table): void {
				$table->dropColumn('legacy_note');
				$table->alterColumn('email', StorageType::string(255));
				$table->addColumn('active', StorageType::bool())->default(true);
			});

			$schema->alterTable('posts', static function (TableAlterBlueprint $table): void {
				$table->dropIndex('idx_posts_user_title');
				$table->addUnique(['user_id', 'title'], 'uniq_posts_user_title');
			});
		});
		$connection->execute('PRAGMA foreign_keys = ON');

		$usersTable = SchemaIntrospectorFactory::forConnection($connection)
			->introspect($connection, ['app_users'])
			->getTable('app_users');
		self::assertNotNull($usersTable);
		self::assertFalse($usersTable->hasColumn('legacy_note'));
		self::assertTrue($usersTable->hasColumn('active'));
		self::assertSame('ada@example.com', $connection->fetchOne('SELECT email FROM app_users')['email']);

		$schema->dropTable('posts');
		$schema->dropTable('posts', ifExists: true);
		self::assertFalse($schema->hasTable('posts'));
	}

	public function testBlueprintsCompileCleanlyToMysqlAndPostgresDdl(): void
	{
		$table = new TableBlueprint('invoices');
		$table->bigId();
		$table->string('number', 64)->nullable(false);
		$table->decimal('total', 12, 2, unsigned: true)->default('0.00');
		$table->bool('paid')->default(false);
		$table->unique('number');

		$from = $table->toTableSchema();

		$mysqlDiff = new SchemaDiff(
			[new CreateTable($from)],
			new DatabaseSchema(),
			new DatabaseSchema(['invoices' => $from]),
		);
		$mysqlSql = DdlCompilerFactory::forDialect(new MySqlDialect())->compile($mysqlDiff)->sqlStatements();
		self::assertStringContainsString('`id` BIGINT NOT NULL AUTO_INCREMENT', $mysqlSql[0]);
		self::assertStringContainsString('DECIMAL(12, 2) UNSIGNED NOT NULL DEFAULT', $mysqlSql[0]);

		$pgDialect = new PostgresDialect();
		$alter = new TableAlterBlueprint();
		$alter->addColumn('notes', StorageType::text())->nullable();
		$alter->alterColumn('number', StorageType::int());
		$alterDiff = $alter->toDiff($from, $pgDialect);

		$pgSql = DdlCompilerFactory::forDialect($pgDialect)->compile($alterDiff)->sqlStatements();
		self::assertContains('ALTER TABLE "invoices" ALTER COLUMN "number" TYPE INTEGER USING "number"::INTEGER', $pgSql);
		self::assertContains('ALTER TABLE "invoices" ADD COLUMN "notes" TEXT NULL', $pgSql);
	}
}
