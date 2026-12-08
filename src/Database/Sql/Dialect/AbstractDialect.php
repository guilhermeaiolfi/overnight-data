<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql\Dialect;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\Sql\InsertResult;
use ON\Data\Database\Sql\InsertResultMode;
use ON\Data\Database\Sql\SqlFragment;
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
		if ($returningColumns !== [] && $this->supportsInsertReturning()) {
			$sql .= ' RETURNING ' . implode(', ', $returningColumns);
		}

		return $sql;
	}

	public function supportsInsertReturning(): bool
	{
		return true;
	}

	public function executeInsert(
		ConnectionInterface $connection,
		SqlFragment $statement,
		InsertResultMode $mode,
		?string $sequence = null,
	): InsertResult {
		if ($mode === InsertResultMode::Returning) {
			$row = $connection->fetchOne($statement->sql, $statement->params);
			$affected = $row === null ? $this->insertAffectedRows($connection, 0) : 1;

			return new InsertResult($affected, row: $row);
		}

		$reportedRows = $connection->execute($statement->sql, $statement->params);
		$affected = $this->insertAffectedRows($connection, max(0, $reportedRows));
		$id = $mode === InsertResultMode::InsertId && $affected > 0 ? $this->lastInsertId($connection, $sequence) : null;

		return new InsertResult($affected, insertId: $id);
	}

	public function compileDate(string $argumentSql): ?string
	{
		return null;
	}

	public function compileExtract(DatePart $part, string $argumentSql): ?string
	{
		return null;
	}

	/**
	 * @param non-negative-int $reportedRows
	 * @return non-negative-int
	 */
	protected function insertAffectedRows(ConnectionInterface $connection, int $reportedRows): int
	{
		return $reportedRows;
	}

	protected function lastInsertId(ConnectionInterface $connection, ?string $sequence): ?string
	{
		$id = $connection->lastInsertId($sequence);

		return $id === false || $id === '' ? null : $id;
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
