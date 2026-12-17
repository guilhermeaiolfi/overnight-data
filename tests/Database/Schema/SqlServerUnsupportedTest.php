<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Exception\UnsupportedDialectException;
use ON\Data\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Definition\Definitions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SqlServerUnsupportedTest extends TestCase
{
	/**
	 * @return iterable<string, array{DatabaseFamily}>
	 */
	public static function unsupportedFamilies(): iterable
	{
		yield 'sqlserver' => [DatabaseFamily::SqlServer];
		yield 'other' => [DatabaseFamily::Other];
	}

	#[DataProvider('unsupportedFamilies')]
	public function testIntrospectorFactoryThrowsUnsupportedDialectException(DatabaseFamily $family): void
	{
		$this->expectException(UnsupportedDialectException::class);
		SchemaIntrospectorFactory::forFamily($family);
	}

	public function testDdlCompilerFactoryThrowsUnsupportedDialectExceptionForSqlServer(): void
	{
		$connection = $this->createConnection(DatabaseFamily::SqlServer);

		$this->expectException(UnsupportedDialectException::class);
		DdlCompilerFactory::forConnection($connection);
	}

	public function testSchemaSynchronizerDiffThrowsUnsupportedDialectExceptionForSqlServer(): void
	{
		$connection = $this->createConnection(DatabaseFamily::SqlServer);

		$this->expectException(UnsupportedDialectException::class);
		(new SchemaSynchronizer())->diff((new Definitions())->build(), $connection);
	}

	private function createConnection(DatabaseFamily $family): ConnectionInterface
	{
		return new class ($family) implements ConnectionInterface {
			public function __construct(private DatabaseFamily $family)
			{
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
