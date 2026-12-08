<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Query\QueryFunction\Standard\Temporal\DatePart;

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

	public function compileDate(string $argumentSql): string
	{
		return "date({$argumentSql})";
	}

	public function compileExtract(DatePart $part, string $argumentSql): string
	{
		$format = match ($part) {
			DatePart::Year => '%Y',
			DatePart::Month => '%m',
			DatePart::Day => '%d',
			DatePart::Hour => '%H',
		};

		return "CAST(strftime('{$format}', {$argumentSql}) AS INTEGER)";
	}

	protected function insertAffectedRows(ConnectionInterface $connection, int $reportedRows): int
	{
		return $reportedRows > 0
			? $reportedRows
			: max(0, (int) ($connection->fetchOne('SELECT CHANGES() AS affected')['affected'] ?? 0));
	}
}
