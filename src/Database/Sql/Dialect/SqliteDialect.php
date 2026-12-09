<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Sql\SqlFragment;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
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

	public function compileInsertAffectedRowsFallback(): SqlFragment
	{
		return SqlFragment::raw('SELECT CHANGES() AS affected');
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

	public function compileStorageType(StorageType $type): string
	{
		return match ($type->kind) {
			StorageTypeKind::INT,
			StorageTypeKind::BIGINT,
			StorageTypeKind::BOOL => 'INTEGER',
			StorageTypeKind::FLOAT => 'REAL',
			StorageTypeKind::DECIMAL => 'NUMERIC',
			StorageTypeKind::STRING,
			StorageTypeKind::TEXT,
			StorageTypeKind::DATE,
			StorageTypeKind::DATETIME,
			StorageTypeKind::TIME,
			StorageTypeKind::JSON,
			StorageTypeKind::UUID => 'TEXT',
			StorageTypeKind::BINARY => 'BLOB',
		};
	}
}
