<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Query\QueryFunction\Standard\Temporal\DatePart;

/** @internal */
final class PostgresDialect extends AbstractDialect
{
	public function family(): DatabaseFamily
	{
		return DatabaseFamily::PostgreSQL;
	}

	public function compileDate(string $argumentSql): string
	{
		return "CAST({$argumentSql} AS DATE)";
	}

	public function compileExtract(DatePart $part, string $argumentSql): string
	{
		$field = strtoupper($part->value);

		return "CAST(EXTRACT({$field} FROM {$argumentSql}) AS INTEGER)";
	}
}
