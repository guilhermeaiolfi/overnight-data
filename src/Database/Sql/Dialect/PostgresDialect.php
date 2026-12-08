<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Query\QueryFunction\Standard\Temporal\TemporalPart;

/** @internal */
final class PostgresDialect extends AbstractDialect
{
	public function family(): DatabaseFamily
	{
		return DatabaseFamily::PostgreSQL;
	}

	public function compileTemporal(TemporalPart $part, string $argumentSql): string
	{
		return match ($part) {
			TemporalPart::Date => "CAST({$argumentSql} AS DATE)",
			TemporalPart::Year => "CAST(EXTRACT(YEAR FROM {$argumentSql}) AS INTEGER)",
			TemporalPart::Month => "CAST(EXTRACT(MONTH FROM {$argumentSql}) AS INTEGER)",
			TemporalPart::Day => "CAST(EXTRACT(DAY FROM {$argumentSql}) AS INTEGER)",
			TemporalPart::Hour => "CAST(EXTRACT(HOUR FROM {$argumentSql}) AS INTEGER)",
		};
	}
}
