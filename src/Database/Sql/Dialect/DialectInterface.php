<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Sql\SqlFragment;
use ON\Data\Mapper\StorageType;
use ON\Data\Query\QueryFunction\Standard\Temporal\DatePart;

/** SQL dialect contract for built-in and custom implementations used by the SQL executors. */
interface DialectInterface
{
	public function family(): DatabaseFamily;

	/** Quotes one identifier, including any literal dots. */
	public function quoteIdentifier(string $identifier): string;

	public function quoteTable(string $table, string $prefix): string;

	public function compileSelectPrefix(?int $limit): SqlFragment;

	public function compileLimitOffset(?int $limit, ?int $offset, bool $hasOrderBy, bool $nested = false): SqlFragment;

	/** @param list<string> $sqlArguments */
	public function compileConcat(array $sqlArguments): string;

	/**
	 * Table and column names are already quoted by the compiler.
	 *
	 * @param list<string> $columns
	 * @param list<string> $valuePlaceholders
	 * @param list<string> $returningColumns
	 * @throws UnsupportedQueryException If returned columns are requested without support.
	 */
	public function compileInsert(string $table, array $columns, array $valuePlaceholders, array $returningColumns): string;

	public function supportsInsertReturning(): bool;

	/** Whether a connection can safely recover a generated key after an INSERT. */
	public function supportsLastInsertId(): bool;

	/** Converts the driver's last insert ID to a storage key or null if none was generated. */
	public function normalizeLastInsertId(string|false $id): int|string|null;

	/** Compiles a single-column count query for an INSERT that reported zero rows or returned no row. */
	public function compileInsertAffectedRowsFallback(): ?SqlFragment;

	/** Compiles conversion to a calendar date or returns null if unsupported. */
	public function compileDate(string $argumentSql): ?string;

	/** Compiles extraction of a numeric date part or returns null if unsupported. */
	public function compileExtract(DatePart $part, string $argumentSql): ?string;

	public function compileStorageType(StorageType $type): string;
}
