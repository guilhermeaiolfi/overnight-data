<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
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

	public function compileStorageType(StorageType $type): string
	{
		return match ($type->kind) {
			StorageTypeKind::INT => 'INTEGER',
			StorageTypeKind::BIGINT => 'BIGINT',
			StorageTypeKind::FLOAT => 'DOUBLE PRECISION',
			StorageTypeKind::DECIMAL => $this->formatPrecisionScaleType('NUMERIC', $type),
			StorageTypeKind::BOOL => 'BOOLEAN',
			StorageTypeKind::STRING => $type->length !== null ? "VARCHAR({$type->length})" : 'TEXT',
			StorageTypeKind::TEXT => 'TEXT',
			StorageTypeKind::BINARY => 'BYTEA',
			StorageTypeKind::DATE => 'DATE',
			StorageTypeKind::DATETIME => $type->precision !== null ? "TIMESTAMP({$type->precision})" : 'TIMESTAMP',
			StorageTypeKind::TIME => $type->precision !== null ? "TIME({$type->precision})" : 'TIME',
			StorageTypeKind::JSON => 'JSONB',
			StorageTypeKind::UUID => 'UUID',
		};
	}
}
