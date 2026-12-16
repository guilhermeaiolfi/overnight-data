<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Diff\SchemaComparator;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Sql\Dialect\MySqlDialect;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MySqlSchemaTest extends TestCase
{
	public function testIntrospectionAndDiffReconcileDisplayWidthsBackingIndexesAndDefaults(): void
	{
		$connection = $this->createStubbedConnection(DatabaseFamily::MySQL, [
			'TABLES' => [
				['TABLE_NAME' => 'users'],
				['TABLE_NAME' => 'posts'],
			],
			'COLUMNS' => [
				[
					'TABLE_NAME' => 'users',
					'COLUMN_NAME' => 'id',
					'COLUMN_TYPE' => 'int(11) unsigned',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => null,
					'EXTRA' => 'auto_increment',
				],
				[
					'TABLE_NAME' => 'users',
					'COLUMN_NAME' => 'email',
					'COLUMN_TYPE' => 'varchar(180)',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => null,
					'EXTRA' => '',
				],
				[
					'TABLE_NAME' => 'users',
					'COLUMN_NAME' => 'active',
					'COLUMN_TYPE' => 'tinyint(1)',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => '1',
					'EXTRA' => '',
				],
				[
					'TABLE_NAME' => 'users',
					'COLUMN_NAME' => 'balance',
					'COLUMN_TYPE' => 'decimal(12,4) unsigned',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => '0.0000',
					'EXTRA' => '',
				],
				[
					'TABLE_NAME' => 'users',
					'COLUMN_NAME' => 'created_at',
					'COLUMN_TYPE' => 'datetime',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => 'CURRENT_TIMESTAMP',
					'EXTRA' => 'DEFAULT_GENERATED',
				],
				[
					'TABLE_NAME' => 'posts',
					'COLUMN_NAME' => 'id',
					'COLUMN_TYPE' => 'int(11) unsigned',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => null,
					'EXTRA' => 'auto_increment',
				],
				[
					'TABLE_NAME' => 'posts',
					'COLUMN_NAME' => 'user_id',
					'COLUMN_TYPE' => 'int(11) unsigned',
					'IS_NULLABLE' => 'NO',
					'COLUMN_DEFAULT' => null,
					'EXTRA' => '',
				],
			],
			'STATISTICS' => [
				['TABLE_NAME' => 'users', 'INDEX_NAME' => 'PRIMARY', 'NON_UNIQUE' => 0, 'COLUMN_NAME' => 'id', 'SEQ_IN_INDEX' => 1],
				['TABLE_NAME' => 'users', 'INDEX_NAME' => 'email_unique', 'NON_UNIQUE' => 0, 'COLUMN_NAME' => 'email', 'SEQ_IN_INDEX' => 1],
				['TABLE_NAME' => 'posts', 'INDEX_NAME' => 'PRIMARY', 'NON_UNIQUE' => 0, 'COLUMN_NAME' => 'id', 'SEQ_IN_INDEX' => 1],
				// Auto-created MySQL FK backing index must NOT produce a DropIndex op.
				['TABLE_NAME' => 'posts', 'INDEX_NAME' => 'fk_posts_user_id', 'NON_UNIQUE' => 1, 'COLUMN_NAME' => 'user_id', 'SEQ_IN_INDEX' => 1],
			],
			'KEY_COLUMN_USAGE' => [
				[
					'TABLE_NAME' => 'posts',
					'CONSTRAINT_NAME' => 'posts_user_fk',
					'COLUMN_NAME' => 'user_id',
					'REFERENCED_TABLE_NAME' => 'users',
					'REFERENCED_COLUMN_NAME' => 'id',
					'DELETE_RULE' => 'CASCADE',
					'UPDATE_RULE' => 'NO ACTION',
				],
			],
		]);

		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('email', 'string')->maxLength(180)->unique(true)->end()
			->field('active', 'bool')->default(true)->end()
			->field('balance', 'decimal')->decimal(12, 4)->unsigned()->default('0.0000')->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->end();
		$definitions->collection('post')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->onDelete(ForeignKeyAction::CASCADE)->end()
			->end();
		$registry = $definitions->build();

		$diff = (new SchemaSynchronizer())->diff($registry, $connection);
		self::assertTrue($diff->isEmpty());
	}

	public function testCompilesInitialTablesWithDeferredCycleForeignKeysAndExecutesWithoutTransaction(): void
	{
		$executedSql = [];
		$transactionCalled = false;
		$connection = new class (DatabaseFamily::MariaDB, $executedSql, $transactionCalled) implements ConnectionInterface {
			/** @param list<string> $executedSql */
			public function __construct(
				private DatabaseFamily $family,
				private array &$executedSql,
				private bool &$transactionCalled,
			) {
			}

			public function family(): DatabaseFamily
			{
				return $this->family;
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
				return [];
			}

			public function fetchOne(string $sql, array $params = []): ?array
			{
				return null;
			}

			public function iterate(string $sql, array $params = []): iterable
			{
				return [];
			}

			public function execute(string $sql, array $params = []): int
			{
				$this->executedSql[] = $sql;

				return 0;
			}

			public function lastInsertId(?string $sequence = null): string|false
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				$this->transactionCalled = true;

				return $callback();
			}
		};

		$definitions = new Definitions();
		$definitions->collection('member')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('team_id', 'int')->unsigned()->nullable(false)->end()
			->end();
		$definitions->collection('team')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('lead_member_id', 'int')->unsigned()->nullable(true)->end()
			->belongsTo('lead', 'member')->innerKey('lead_member_id')->outerKey('id')->end()
			->end();
		$definitions->getCollection('member')
			?->belongsTo('team', 'team')->innerKey('team_id')->outerKey('id')->end()
			->end();
		$registry = $definitions->build();

		$result = (new SchemaSynchronizer())->push($registry, $connection);

		self::assertTrue($result->applied);
		self::assertFalse($transactionCalled);
		self::assertCount(3, $executedSql);
		self::assertStringContainsString('CREATE TABLE `team`', $executedSql[0]);
		self::assertStringNotContainsString('ENGINE=', $executedSql[0]);
		self::assertStringNotContainsString('CHARSET=', $executedSql[0]);
		self::assertStringContainsString('INT UNSIGNED NOT NULL AUTO_INCREMENT', $executedSql[0]);
		self::assertStringContainsString('CREATE TABLE `member`', $executedSql[1]);
		self::assertStringContainsString('CONSTRAINT `fk_member_team_id` FOREIGN KEY', $executedSql[1]);
		self::assertStringContainsString('ALTER TABLE `team` ADD CONSTRAINT `fk_team_lead_member_id` FOREIGN KEY', $executedSql[2]);
	}

	public function testStripsAutoIncrementBeforeDroppingPrimaryKeyOnMySql(): void
	{
		$dialect = new MySqlDialect();
		$compiler = DdlCompilerFactory::forDialect($dialect);

		$from = new DatabaseSchema([
			'items' => new TableSchema(
				name: 'items',
				columns: [
					'id' => new ColumnSchema('id', StorageType::int(), autoIncrement: true),
					'slug' => new ColumnSchema('slug', StorageType::string(64)),
				],
				primaryKey: ['id'],
			),
		]);
		$to = new DatabaseSchema([
			'items' => new TableSchema(
				name: 'items',
				columns: [
					'id' => new ColumnSchema('id', StorageType::int(), autoIncrement: false),
					'slug' => new ColumnSchema('slug', StorageType::string(64)),
				],
				primaryKey: ['id', 'slug'],
			),
		]);

		$diff = (new SchemaComparator())->compare($from, $to, $dialect);
		$sql = $compiler->compile($diff)->sqlStatements();

		$modifyPos = array_search('ALTER TABLE `items` MODIFY COLUMN `id` INT NOT NULL', $sql, true);
		$dropPkPos = array_search('ALTER TABLE `items` DROP PRIMARY KEY', $sql, true);
		$addPkPos = array_search('ALTER TABLE `items` ADD PRIMARY KEY (`id`, `slug`)', $sql, true);

		self::assertNotFalse($modifyPos);
		self::assertNotFalse($dropPkPos);
		self::assertNotFalse($addPkPos);
		self::assertLessThan($dropPkPos, $modifyPos);
		self::assertLessThan($addPkPos, $dropPkPos);
	}

	/**
	 * @param array<string, list<array<string, mixed>>> $responses
	 */
	private function createStubbedConnection(DatabaseFamily $family, array $responses): ConnectionInterface
	{
		return new class ($family, $responses) implements ConnectionInterface {
			/** @param array<string, list<array<string, mixed>>> $responses */
			public function __construct(
				private DatabaseFamily $family,
				private array $responses,
			) {
			}

			public function family(): DatabaseFamily
			{
				return $this->family;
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
				foreach ($this->responses as $needle => $rows) {
					if (str_contains($sql, $needle)) {
						return $rows;
					}
				}

				throw new RuntimeException('Unexpected SQL: ' . $sql);
			}

			public function fetchOne(string $sql, array $params = []): ?array
			{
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
	}
}
