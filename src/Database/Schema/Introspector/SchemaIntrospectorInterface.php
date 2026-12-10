<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Introspector;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\Schema\DatabaseSchema;

interface SchemaIntrospectorInterface
{
	/**
	 * @param list<string>|null $tables Optional allow-list of table names (already prefixed if applicable)
	 */
	public function introspect(ConnectionInterface $connection, ?array $tables = null): DatabaseSchema;
}
