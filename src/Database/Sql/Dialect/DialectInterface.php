<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Sql\InsertResult;
use ON\Data\Database\Sql\InsertResultMode;
use ON\Data\Database\Sql\SqlFragment;
use ON\Data\ORM\Exception\InvalidCommandException;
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
	 */
	public function compileInsert(string $table, array $columns, array $valuePlaceholders, array $returningColumns): string;

	public function supportsInsertReturning(): bool;

	/**
	 * Executes a single-row INSERT. Returning expects a statement that returns columns.
	 * InsertId requests the generated ID, with an optional sequence name.
	 *
	 * @throws InvalidCommandException Before writing if the requested result is unsupported.
	 */
	public function executeInsert(
		ConnectionInterface $connection,
		SqlFragment $statement,
		InsertResultMode $mode,
		?string $sequence = null,
	): InsertResult;

	/** Compiles conversion to a calendar date or returns null if unsupported. */
	public function compileDate(string $argumentSql): ?string;

	/** Compiles extraction of a numeric date part or returns null if unsupported. */
	public function compileExtract(DatePart $part, string $argumentSql): ?string;
}
