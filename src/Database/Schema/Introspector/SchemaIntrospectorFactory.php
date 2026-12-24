<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Introspector;

use ON\Data\Database\Schema\Exception\UnsupportedDialectException;
use ON\Database\ConnectionInterface;
use ON\Database\DatabaseFamily;

final class SchemaIntrospectorFactory
{
	public static function forConnection(ConnectionInterface $connection): SchemaIntrospectorInterface
	{
		return self::forFamily($connection->family());
	}

	public static function forFamily(DatabaseFamily $family): SchemaIntrospectorInterface
	{
		return match ($family) {
			DatabaseFamily::Sqlite => new SqliteSchemaIntrospector(),
			DatabaseFamily::MySQL, DatabaseFamily::MariaDB => new MySqlSchemaIntrospector(),
			DatabaseFamily::PostgreSQL => new PostgresSchemaIntrospector(),
			DatabaseFamily::SqlServer, DatabaseFamily::Other => throw UnsupportedDialectException::forFamily($family),
		};
	}
}
