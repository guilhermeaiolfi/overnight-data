<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Sql\SqlFragment;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\Query\QueryFunction\Standard\Temporal\TemporalPart;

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
	 * Recovers the count after an insert reported zero affected rows or returned no row.
	 *
	 * @return non-negative-int Zero when no fallback is available.
	 */
	public function recoverInsertAffectedRows(ConnectionInterface $connection): int;

	/**
	 * Checks generated-key readback before executing an insert without returned columns.
	 *
	 * @throws InvalidCommandException If reading the last insert ID would be unsafe.
	 */
	public function assertCanReadLastInsertId(): void;

	/** Reads the generated key after a successful insert, or null if unavailable. */
	public function readLastInsertId(ConnectionInterface $connection, ?string $sequence): ?string;

	public function compileTemporal(TemporalPart $part, string $argumentSql): ?string;
}
