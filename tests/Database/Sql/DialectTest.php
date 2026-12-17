<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Sql;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\DatabasePlatformInterface;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\Dialect\AbstractDialect;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Database\Sql\Dialect\MySqlDialect;
use ON\Data\Database\Sql\Dialect\PostgresDialect;
use ON\Data\Database\Sql\Dialect\SqliteDialect;
use ON\Data\Database\Sql\Dialect\SqlServerDialect;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Database\Sql\SqlQueryCompiler;
use ON\Data\Database\Sql\SqlQueryExecutor;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\DeleteCommand;
use function ON\Data\Query\query;
use ON\Data\Query\QueryFunction\QueryFunctionInterface;
use ON\Data\Query\QueryFunction\Standard\Temporal\DatePart;
use ON\Data\Query\QueryFunction\Standard\Temporal\DateValue;
use ON\Data\Query\QueryFunction\Standard\Temporal\Year;
use ON\Data\Query\QueryFunction\UnsupportedQueryFunctionException;
use function ON\Data\Query\x;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class DialectTest extends TestCase
{
	#[RequiresPhpExtension('pdo_sqlite')]
	public function testExecutorsAcceptACustomDialectWithItsOwnTableQuoting(): void
	{
		$connection = new PdoConnection(new PDO('sqlite::memory:'));
		$connection->execute('CREATE TABLE "archive.notes" (id INTEGER PRIMARY KEY)');
		$connection->execute('INSERT INTO "archive.notes" (id) VALUES (7)');

		$sqlite = new SqliteDialect();
		$dialect = $this->createStub(DialectInterface::class);
		$dialect->method('family')->willReturn(DatabaseFamily::Sqlite);
		$dialect->method('quoteIdentifier')->willReturnCallback($sqlite->quoteIdentifier(...));
		$dialect->method('quoteTable')->willReturnCallback(
			static fn (string $table, string $prefix): string => $sqlite->quoteIdentifier($prefix . $table),
		);
		$dialect->method('compileSelectPrefix')->willReturnCallback($sqlite->compileSelectPrefix(...));
		$dialect->method('compileLimitOffset')->willReturnCallback($sqlite->compileLimitOffset(...));

		$notes = (new Definitions())->collection('notes')->table('archive.notes')->field('id', 'int')->end()
			->end()->build()->getCollection('notes');
		$query = query($notes);
		$query->select($query->id);
		$queries = new SqlQueryExecutor($connection, ConversionGateway::createDefault(), dialect: $dialect);
		$commands = new SqlCommandExecutor($connection, dialect: $dialect);

		self::assertSame([['id' => 7]], $queries->fetchAll($query));
		self::assertSame(1, $commands->execute(new DeleteCommand($notes, ['id' => 7]))->getAffectedRows());
		self::assertSame([], $queries->fetchAll($query));
	}

	#[DataProvider('mariaDbVersions')]
	public function testMariaDbVersionDeterminesInsertReturning(string $version, bool $expected): void
	{
		$pdo = $this->createStub(PDO::class);
		$pdo->method('getAttribute')->willReturnMap([
			[PDO::ATTR_DRIVER_NAME, 'mysql'],
			[PDO::ATTR_SERVER_VERSION, $version],
		]);
		$connection = new PdoConnection($pdo);

		self::assertSame(DatabaseFamily::MariaDB, $connection->family());
		self::assertSame($expected, DialectFactory::forConnection($connection)->supportsInsertReturning());
	}

	public static function mariaDbVersions(): iterable
	{
		yield 'older version' => ['5.5.5-10.4.33-MariaDB', false];
		yield 'first supporting version' => ['5.5.5-10.5.0-MariaDB', true];
		yield 'distribution version string' => ['10.11.6-MariaDB-0+deb12u1', true];
	}

	public function testSqlServerUsesTopForZeroLimitAndAllowsOrderingInDerivedQueries(): void
	{
		$dialect = new SqlServerDialect();
		$select = $dialect->compileSelectPrefix(0);
		self::assertSame('SELECT TOP (?)', $select->sql());
		self::assertSame([0], $select->parameters());
		self::assertSame('', $dialect->compileLimitOffset(0, 5, true, nested: true)->sql());

		$pagination = $dialect->compileLimitOffset(null, null, true, nested: true);
		self::assertSame('OFFSET ? ROWS', $pagination->sql());
		self::assertSame([0], $pagination->parameters());
	}

	public function testSqlServerBindsNestedParametersInPlaceholderOrder(): void
	{
		$notes = (new Definitions())->collection('notes')->table('app.notes')->field('id', 'int')->end()
			->end()->build()->getCollection('notes');
		$inner = query($notes);
		$inner->select($inner->id)->where($inner->id->gt(10))->orderBy($inner->id->asc());
		$wrapped = $inner->as('wrapped');
		$query = query($wrapped)
			->select(x()->rawSql('?', ['note'])->as('label'))
			->where($wrapped->field('id')->lt(20))
			->limit(0);
		$compiler = new SqlQueryCompiler(
			new SqlServerDialect(),
			$this->createStub(DatabasePlatformInterface::class),
			ConversionGateway::createDefault(),
			'prefix_',
		);

		$statement = $compiler->compile($query);

		self::assertSame(
			'SELECT TOP (?) ? AS [label] FROM (SELECT [q1].[id] AS [id] FROM [app].[prefix_notes] AS [q1]'
				. ' WHERE [q1].[id] > ? ORDER BY [q1].[id] ASC OFFSET ? ROWS) AS [wrapped] WHERE [wrapped].[id] < ?',
			$statement->sql,
		);
		self::assertSame([0, 'note', 10, 0, 20], $statement->params);
	}

	#[DataProvider('dialects')]
	public function testDml(
		DialectInterface $dialect,
		string $alias,
		string $table,
		string $emptyInsert,
		string $insert,
		string $concat,
		string $offsetOnly,
		string $pagination,
		array $params,
	): void {
		self::assertSame($alias, $dialect->quoteIdentifier('a."b`c]'));
		self::assertSame($table, $dialect->quoteTable('app.users', 'on_'));
		$id = $dialect->quoteIdentifier('id');
		$name = $dialect->quoteIdentifier('name');
		$returning = $dialect->supportsInsertReturning() ? [$id] : [];
		self::assertSame($emptyInsert, $dialect->compileInsert($table, [], [], $returning));
		self::assertSame($insert, $dialect->compileInsert($table, [$name], ['?'], $returning));
		self::assertSame($concat, $dialect->compileConcat(['?', '?']));

		$offset = $dialect->compileLimitOffset(null, 8, false);
		self::assertSame($offsetOnly, $offset->sql());
		self::assertSame([8], $offset->parameters());

		$page = $dialect->compileLimitOffset(5, 8, true);
		self::assertSame($pagination, $page->sql());
		self::assertSame($params, $page->parameters());
	}

	public static function dialects(): iterable
	{
		yield 'SQLite' => [
			new SqliteDialect(),
			'"a.""b`c]"', '"app"."on_users"',
			'INSERT INTO "app"."on_users" DEFAULT VALUES RETURNING "id"',
			'INSERT INTO "app"."on_users" ("name") VALUES (?) RETURNING "id"',
			'(? || ?)', 'LIMIT -1 OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'PostgreSQL' => [
			new PostgresDialect(),
			'"a.""b`c]"', '"app"."on_users"',
			'INSERT INTO "app"."on_users" DEFAULT VALUES RETURNING "id"',
			'INSERT INTO "app"."on_users" ("name") VALUES (?) RETURNING "id"',
			'(? || ?)', 'OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'MySQL' => [
			new MySqlDialect(),
			'`a."b``c]`', '`app`.`on_users`',
			'INSERT INTO `app`.`on_users` () VALUES ()',
			'INSERT INTO `app`.`on_users` (`name`) VALUES (?)',
			'CONCAT(?, ?)', 'LIMIT 18446744073709551615 OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'MariaDB' => [
			new MySqlDialect(DatabaseFamily::MariaDB, true),
			'`a."b``c]`', '`app`.`on_users`',
			'INSERT INTO `app`.`on_users` () VALUES () RETURNING `id`',
			'INSERT INTO `app`.`on_users` (`name`) VALUES (?) RETURNING `id`',
			'CONCAT(?, ?)', 'LIMIT 18446744073709551615 OFFSET ?', 'LIMIT ? OFFSET ?', [5, 8],
		];
		yield 'SQL Server' => [
			new SqlServerDialect(),
			'[a."b`c]]]', '[app].[on_users]',
			'INSERT INTO [app].[on_users] OUTPUT INSERTED.[id] DEFAULT VALUES',
			'INSERT INTO [app].[on_users] ([name]) OUTPUT INSERTED.[id] VALUES (?)',
			'CONCAT(?, ?)', 'ORDER BY (SELECT NULL) OFFSET ? ROWS', 'OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [8, 5],
		];
	}

	#[DataProvider('dialectsWithoutInsertReturning')]
	public function testCompileInsertRejectsUnsupportedReturningColumns(DialectInterface $dialect): void
	{
		$this->expectException(UnsupportedQueryException::class);
		$dialect->compileInsert('notes', [], [], ['id']);
	}

	/** @return iterable<string, array{DialectInterface}> */
	public static function dialectsWithoutInsertReturning(): iterable
	{
		yield 'default syntax' => [new MySqlDialect()];
		yield 'SQL Server syntax' => [new SqlServerDialect(returning: false)];
	}

	#[DataProvider('temporalDialects')]
	public function testDialectsCompileTemporalFunctions(
		DialectInterface $dialect,
		string $argSql,
		string $expectedDate,
		string $expectedYear,
		string $expectedMonth,
		string $expectedDay,
		string $expectedHour,
	): void {
		self::assertSame($expectedDate, $dialect->compileDate($argSql));
		self::assertSame($expectedYear, $dialect->compileExtract(DatePart::Year, $argSql));
		self::assertSame($expectedMonth, $dialect->compileExtract(DatePart::Month, $argSql));
		self::assertSame($expectedDay, $dialect->compileExtract(DatePart::Day, $argSql));
		self::assertSame($expectedHour, $dialect->compileExtract(DatePart::Hour, $argSql));
	}

	public static function temporalDialects(): iterable
	{
		yield 'SQLite' => [
			new SqliteDialect(),
			'"q0"."created_at"',
			'date("q0"."created_at")',
			'CAST(strftime(\'%Y\', "q0"."created_at") AS INTEGER)',
			'CAST(strftime(\'%m\', "q0"."created_at") AS INTEGER)',
			'CAST(strftime(\'%d\', "q0"."created_at") AS INTEGER)',
			'CAST(strftime(\'%H\', "q0"."created_at") AS INTEGER)',
		];
		yield 'PostgreSQL' => [
			new PostgresDialect(),
			'"q0"."created_at"',
			'CAST("q0"."created_at" AS DATE)',
			'CAST(EXTRACT(YEAR FROM "q0"."created_at") AS INTEGER)',
			'CAST(EXTRACT(MONTH FROM "q0"."created_at") AS INTEGER)',
			'CAST(EXTRACT(DAY FROM "q0"."created_at") AS INTEGER)',
			'CAST(EXTRACT(HOUR FROM "q0"."created_at") AS INTEGER)',
		];
		yield 'MySQL' => [
			new MySqlDialect(),
			'`q0`.`created_at`',
			'DATE(`q0`.`created_at`)',
			'YEAR(`q0`.`created_at`)',
			'MONTH(`q0`.`created_at`)',
			'DAY(`q0`.`created_at`)',
			'HOUR(`q0`.`created_at`)',
		];
		yield 'SQL Server' => [
			new SqlServerDialect(),
			'[q0].[created_at]',
			'CAST([q0].[created_at] AS DATE)',
			'YEAR([q0].[created_at])',
			'MONTH([q0].[created_at])',
			'DAY([q0].[created_at])',
			'DATEPART(hour, [q0].[created_at])',
		];
	}

	/** @param class-string<QueryFunctionInterface> $function */
	#[DataProvider('unsupportedTemporalFunctions')]
	public function testTemporalFunctionsThrowUnsupportedWhenDialectReturnsNull(string $function): void
	{
		$dialect = new class () extends AbstractDialect {
			public function family(): DatabaseFamily
			{
				return DatabaseFamily::SqlServer;
			}
		};
		$platform = $this->createStub(DatabasePlatformInterface::class);
		$platform->method('family')->willReturn(DatabaseFamily::Sqlite);
		$events = (new Definitions())->collection('events')->field('createdAt', 'datetime')->end()
			->end()->build()->getCollection('events');
		$query = query($events);
		$query->select(x()->fn()->call($function, $query->createdAt)->as('date_value'));
		$compiler = new SqlQueryCompiler($dialect, $platform, ConversionGateway::createDefault());

		$this->expectException(UnsupportedQueryFunctionException::class);
		$this->expectExceptionMessage(sprintf('Query function %s is not supported on database platform sqlserver.', $function));
		$compiler->compile($query);
	}

	/** @return iterable<string, array{class-string<QueryFunctionInterface>}> */
	public static function unsupportedTemporalFunctions(): iterable
	{
		yield 'date conversion' => [DateValue::class];
		yield 'date part extraction' => [Year::class];
	}
}
