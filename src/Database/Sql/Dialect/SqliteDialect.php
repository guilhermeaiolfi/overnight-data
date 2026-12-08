<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Query\QueryFunction\Standard\Temporal\TemporalPart;

/** @internal */
final class SqliteDialect extends AbstractDialect
{
	protected const UNLIMITED = 'LIMIT -1';

	public function __construct(private readonly bool $returning = true)
	{
	}

	public function family(): DatabaseFamily
	{
		return DatabaseFamily::Sqlite;
	}

	public function supportsInsertReturning(): bool
	{
		return $this->returning;
	}

	public function recoverInsertAffectedRows(ConnectionInterface $connection): int
	{
		return max(0, (int) ($connection->fetchOne('SELECT CHANGES() AS affected')['affected'] ?? 0));
	}

	public function compileTemporal(TemporalPart $part, string $argumentSql): string
	{
		return match ($part) {
			TemporalPart::Date => "date({$argumentSql})",
			TemporalPart::Year => "CAST(strftime('%Y', {$argumentSql}) AS INTEGER)",
			TemporalPart::Month => "CAST(strftime('%m', {$argumentSql}) AS INTEGER)",
			TemporalPart::Day => "CAST(strftime('%d', {$argumentSql}) AS INTEGER)",
			TemporalPart::Hour => "CAST(strftime('%H', {$argumentSql}) AS INTEGER)",
		};
	}
}
