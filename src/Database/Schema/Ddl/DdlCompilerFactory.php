<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\Exception\UnsupportedDialectException;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Database\Sql\Dialect\DialectInterface;

final class DdlCompilerFactory
{
	public static function forConnection(ConnectionInterface $connection): DdlCompilerInterface
	{
		return self::forDialect(DialectFactory::forConnection($connection));
	}

	public static function forDialect(DialectInterface $dialect): DdlCompilerInterface
	{
		return match ($dialect->family()) {
			DatabaseFamily::Sqlite => new SqliteDdlCompiler($dialect),
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => new MySqlDdlCompiler($dialect),
			DatabaseFamily::PostgreSQL => new PostgresDdlCompiler($dialect),
			default => throw UnsupportedDialectException::forFamily($dialect->family()),
		};
	}
}
