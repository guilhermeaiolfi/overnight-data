<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Sql\SqlFragment;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;
use ON\Data\Query\QueryFunction\Standard\Temporal\DatePart;

/** @internal */
abstract class AbstractDialect implements DialectInterface
{
	protected const OPEN_QUOTE = '"';
	protected const CLOSE_QUOTE = '"';
	protected const UNLIMITED = '';
	protected const DEFAULT_VALUES = 'DEFAULT VALUES';

	final public function quoteIdentifier(string $identifier): string
	{
		$close = static::CLOSE_QUOTE;

		return static::OPEN_QUOTE . str_replace($close, $close . $close, $identifier) . $close;
	}

	final public function quoteTable(string $table, string $prefix): string
	{
		$parts = explode('.', $table);
		$last = array_key_last($parts);
		$parts[$last] = $prefix . $parts[$last];

		return implode('.', array_map($this->quoteIdentifier(...), $parts));
	}

	public function compileSelectPrefix(?int $limit): SqlFragment
	{
		return SqlFragment::raw('SELECT');
	}

	public function compileLimitOffset(?int $limit, ?int $offset, bool $hasOrderBy, bool $nested = false): SqlFragment
	{
		$parts = [];
		$params = [];
		if ($limit !== null) {
			$parts[] = 'LIMIT ?';
			$params[] = $limit;
		} elseif ($offset !== null && static::UNLIMITED !== '') {
			$parts[] = static::UNLIMITED;
		}

		if ($offset !== null) {
			$parts[] = 'OFFSET ?';
			$params[] = $offset;
		}

		return SqlFragment::withParameters(implode(' ', $parts), $params);
	}

	public function compileConcat(array $sqlArguments): string
	{
		return '(' . implode(' || ', $sqlArguments) . ')';
	}

	public function compileInsert(string $table, array $columns, array $valuePlaceholders, array $returningColumns): string
	{
		$sql = 'INSERT INTO ' . $table . $this->insertColumns($columns) . ' ' . $this->insertValues($valuePlaceholders);
		if ($returningColumns !== []) {
			$this->assertSupportsInsertReturning();
			$sql .= ' RETURNING ' . implode(', ', $returningColumns);
		}

		return $sql;
	}

	public function supportsInsertReturning(): bool
	{
		return true;
	}

	public function supportsLastInsertId(): bool
	{
		return true;
	}

	public function normalizeLastInsertId(string|false $id): int|string|null
	{
		if ($id === false || $id === '') {
			return null;
		}

		$integer = filter_var($id, FILTER_VALIDATE_INT);

		return $integer === false ? $id : $integer;
	}

	public function compileInsertAffectedRowsFallback(): ?SqlFragment
	{
		return null;
	}

	public function compileDate(string $argumentSql): ?string
	{
		return null;
	}

	public function compileExtract(DatePart $part, string $argumentSql): ?string
	{
		return null;
	}

	public function compileStorageType(StorageType $type): string
	{
		return match ($type->kind) {
			StorageTypeKind::INT => 'INTEGER',
			StorageTypeKind::BIGINT => 'BIGINT',
			StorageTypeKind::FLOAT => 'DOUBLE PRECISION',
			StorageTypeKind::DECIMAL => $this->formatPrecisionScaleType('DECIMAL', $type),
			StorageTypeKind::BOOL => 'BOOLEAN',
			StorageTypeKind::STRING => $type->length !== null ? "VARCHAR({$type->length})" : 'VARCHAR(255)',
			StorageTypeKind::TEXT => 'TEXT',
			StorageTypeKind::BINARY => $type->length !== null ? "VARBINARY({$type->length})" : 'BLOB',
			StorageTypeKind::DATE => 'DATE',
			StorageTypeKind::DATETIME => $type->precision !== null ? "TIMESTAMP({$type->precision})" : 'TIMESTAMP',
			StorageTypeKind::TIME => $type->precision !== null ? "TIME({$type->precision})" : 'TIME',
			StorageTypeKind::JSON => 'TEXT',
			StorageTypeKind::UUID => 'CHAR(36)',
		};
	}

	protected function formatPrecisionScaleType(string $keyword, StorageType $type, ?string $default = null): string
	{
		if ($type->precision === null) {
			return $default ?? $keyword;
		}

		return $type->scale !== null
			? sprintf('%s(%d, %d)', $keyword, $type->precision, $type->scale)
			: sprintf('%s(%d)', $keyword, $type->precision);
	}

	final protected function assertSupportsInsertReturning(): void
	{
		if (! $this->supportsInsertReturning()) {
			throw UnsupportedQueryException::forReason('This dialect does not support returning columns from INSERT.');
		}
	}

	/** @param list<string> $columns */
	protected function insertColumns(array $columns): string
	{
		return $columns === [] ? '' : ' (' . implode(', ', $columns) . ')';
	}

	/** @param list<string> $values */
	protected function insertValues(array $values): string
	{
		return $values === [] ? static::DEFAULT_VALUES : 'VALUES (' . implode(', ', $values) . ')';
	}
}
