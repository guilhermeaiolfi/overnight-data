<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use InvalidArgumentException;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Data\Query\QueryFunction\Standard\Temporal\DatePart;

/** @internal */
final class MySqlDialect extends AbstractDialect
{
	protected const OPEN_QUOTE = '`';
	protected const CLOSE_QUOTE = '`';
	protected const UNLIMITED = 'LIMIT 18446744073709551615';
	protected const DEFAULT_VALUES = '() VALUES ()';

	public function __construct(
		private readonly DatabaseFamily $family = DatabaseFamily::MySQL,
		private readonly bool $returning = false,
	) {
		if ($family !== DatabaseFamily::MySQL && $family !== DatabaseFamily::MariaDB) {
			throw new InvalidArgumentException('MySqlDialect requires the MySQL or MariaDB family.');
		}
	}

	public function family(): DatabaseFamily
	{
		return $this->family;
	}

	public function compileConcat(array $sqlArguments): string
	{
		return 'CONCAT(' . implode(', ', $sqlArguments) . ')';
	}

	public function supportsInsertReturning(): bool
	{
		return $this->family === DatabaseFamily::MariaDB && $this->returning;
	}

	public function normalizeLastInsertId(string|false $id): int|string|null
	{
		return $id === '0' ? null : parent::normalizeLastInsertId($id);
	}

	public function compileDate(string $argumentSql): string
	{
		return "DATE({$argumentSql})";
	}

	public function compileExtract(DatePart $part, string $argumentSql): string
	{
		return strtoupper($part->value) . "({$argumentSql})";
	}

	public function compileStorageType(StorageType $type): string
	{
		$unsigned = $type->unsigned ? ' UNSIGNED' : '';

		return match ($type->kind) {
			StorageTypeKind::INT => 'INT' . $unsigned,
			StorageTypeKind::BIGINT => 'BIGINT' . $unsigned,
			StorageTypeKind::FLOAT => 'DOUBLE' . $unsigned,
			StorageTypeKind::DECIMAL => $this->formatPrecisionScaleType('DECIMAL', $type, 'DECIMAL(10, 2)') . $unsigned,
			StorageTypeKind::BOOL => 'TINYINT(1)',
			StorageTypeKind::STRING => sprintf('VARCHAR(%d)', $type->length ?? 255),
			StorageTypeKind::TEXT => 'TEXT',
			StorageTypeKind::BINARY => $type->length !== null ? "VARBINARY({$type->length})" : 'BLOB',
			StorageTypeKind::DATE => 'DATE',
			StorageTypeKind::DATETIME => $type->precision !== null ? "DATETIME({$type->precision})" : 'DATETIME',
			StorageTypeKind::TIME => $type->precision !== null ? "TIME({$type->precision})" : 'TIME',
			StorageTypeKind::JSON => 'JSON',
			StorageTypeKind::UUID => 'CHAR(36)',
		};
	}
}
