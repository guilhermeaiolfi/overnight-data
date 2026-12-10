<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\Diff\AddColumn;
use ON\Data\Database\Schema\Diff\AddForeignKey;
use ON\Data\Database\Schema\Diff\AddIndex;
use ON\Data\Database\Schema\Diff\AlterColumn;
use ON\Data\Database\Schema\Diff\ChangePrimaryKey;
use ON\Data\Database\Schema\Diff\CreateTable;
use ON\Data\Database\Schema\Diff\DropColumn;
use ON\Data\Database\Schema\Diff\DropForeignKey;
use ON\Data\Database\Schema\Diff\DropIndex;
use ON\Data\Database\Schema\Diff\DropTable;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Diff\SchemaOperationInterface;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Definition\Field\SqlDefault;

final class SqliteDdlCompiler extends AbstractDdlCompiler
{
	public function compile(SchemaDiff $diff): DdlPlan
	{
		if ($diff->isEmpty()) {
			return new DdlPlan(warnings: $diff->warnings);
		}

		$creates = [];
		$drops = [];
		$perTableOps = [];

		foreach ($diff->operations as $op) {
			if ($op instanceof CreateTable) {
				$creates[] = $op;
			} elseif ($op instanceof DropTable) {
				$drops[] = $op;
			} else {
				$perTableOps[$op->tableName()][] = $op;
			}
		}

		$statements = [];
		$requiresForeignKeysDisabled = false;

		$orderedDrops = $this->orderDropTables($drops);
		foreach ($orderedDrops as $drop) {
			$statements[] = new DdlStatement(
				sql: sprintf('DROP TABLE %s', $this->quoteTable($drop->table->name)),
				destructive: true,
			);
		}

		['ordered' => $orderedCreates] = $this->orderCreateTables($creates);
		foreach ($orderedCreates as $create) {
			foreach ($this->compileCreateTableStatements($create->table) as $stmt) {
				$statements[] = $stmt;
			}
		}

		foreach ($perTableOps as $tableName => $ops) {
			if (self::operationsRequireTableRebuild($ops)) {
				$requiresForeignKeysDisabled = true;
				$fromTable = $diff->fromSchema->getTable($tableName);
				$toTable = $diff->toSchema->getTable($tableName);
				if ($fromTable === null || $toTable === null) {
					throw new SchemaException(sprintf('SQLite table rebuild for "%s" requires both fromSchema and toSchema definitions.', $tableName));
				}

				foreach ($this->compileTableRebuild($fromTable, $toTable, $ops) as $stmt) {
					$statements[] = $stmt;
				}

				continue;
			}

			foreach ($this->compileInPlaceOperations($tableName, $ops) as $stmt) {
				$statements[] = $stmt;
			}
		}

		return new DdlPlan(
			statements: $statements,
			requiresForeignKeysDisabled: $requiresForeignKeysDisabled,
			warnings: $diff->warnings,
		);
	}

	/**
	 * @return list<DdlStatement>
	 */
	private function compileCreateTableStatements(TableSchema $table, ?string $overrideTableName = null): array
	{
		$targetName = $overrideTableName ?? $table->name;
		$clauses = [];
		$hasSingleAutoincrementPk = false;

		foreach ($table->columns as $column) {
			$isSingleAutoincrementPk = $table->isSingleAutoIncrementPk($column->name);
			if ($isSingleAutoincrementPk) {
				$hasSingleAutoincrementPk = true;
			}

			$clauses[] = $this->compileColumnDefinition($column, $isSingleAutoincrementPk);
		}

		if ($table->primaryKey !== [] && ! $hasSingleAutoincrementPk) {
			$clauses[] = sprintf('PRIMARY KEY (%s)', $this->quoteIdentifierList($table->primaryKey));
		}

		foreach ($table->foreignKeys as $fk) {
			$clauses[] = $this->compileForeignKeyConstraint($fk);
		}

		$statements = [
			new DdlStatement(
				sql: sprintf(
					"CREATE TABLE %s (\n\t%s\n)",
					$this->quoteTable($targetName),
					implode(",\n\t", $clauses),
				),
				destructive: false,
			),
		];

		if ($overrideTableName === null) {
			foreach ($table->indexes as $index) {
				$statements[] = new DdlStatement(
					sql: $this->compileCreateIndexSql($table->name, $index->name, $index->columns, $index->unique),
				);
			}
		}

		return $statements;
	}

	private function compileColumnDefinition(ColumnSchema $column, bool $inlineAutoincrementPk): string
	{
		if ($inlineAutoincrementPk) {
			return sprintf('%s INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL', $this->quoteIdentifier($column->name));
		}

		$parts = [
			$this->quoteIdentifier($column->name),
			$this->compileColumnType($column),
			$column->nullable ? 'NULL' : 'NOT NULL',
		];

		if ($column->hasDefault) {
			$parts[] = 'DEFAULT ' . $this->formatSqliteDefault($column);
		}

		return implode(' ', $parts);
	}

	private function formatSqliteDefault(ColumnSchema $column): string
	{
		if ($column->default instanceof SqlDefault) {
			$expr = trim($column->default->expression);
			$upper = strtoupper($expr);
			if (in_array($upper, ['CURRENT_TIMESTAMP', 'CURRENT_DATE', 'CURRENT_TIME'], true)) {
				return $upper;
			}

			if (! str_starts_with($expr, '(')) {
				return '(' . $expr . ')';
			}

			return $expr;
		}

		return $this->formatDefaultLiteral($column->default, $column);
	}

	/**
	 * Determine whether the given per-table operations require a 12-step SQLite table rebuild.
	 *
	 * @param list<SchemaOperationInterface> $ops
	 */
	public static function operationsRequireTableRebuild(array $ops): bool
	{
		foreach ($ops as $op) {
			if (
				$op instanceof AlterColumn
				|| $op instanceof ChangePrimaryKey
				|| $op instanceof DropColumn
				|| $op instanceof AddForeignKey
				|| $op instanceof DropForeignKey
			) {
				return true;
			}

			if ($op instanceof DropIndex && str_starts_with($op->index->name, 'sqlite_autoindex_')) {
				return true;
			}

			if ($op instanceof AddColumn) {
				$col = $op->column;
				if (! $col->nullable && ! $col->hasDefault) {
					return true;
				}
				if ($col->autoIncrement || $col->default instanceof SqlDefault) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param list<SchemaOperationInterface> $ops
	 * @return list<DdlStatement>
	 */
	private function compileInPlaceOperations(string $tableName, array $ops): array
	{
		$statements = [];

		foreach ($ops as $op) {
			if ($op instanceof DropIndex) {
				$statements[] = new DdlStatement(
					sql: sprintf('DROP INDEX %s', $this->quoteIdentifier($op->index->name)),
				);
			}
		}

		foreach ($ops as $op) {
			if ($op instanceof AddColumn) {
				$statements[] = new DdlStatement(
					sql: sprintf(
						'ALTER TABLE %s ADD COLUMN %s',
						$this->quoteTable($tableName),
						$this->compileColumnDefinition($op->column, false),
					),
				);
			}
		}

		foreach ($ops as $op) {
			if ($op instanceof AddIndex) {
				$statements[] = new DdlStatement(
					sql: $this->compileCreateIndexSql($tableName, $op->index->name, $op->index->columns, $op->index->unique),
				);
			}
		}

		return $statements;
	}

	/**
	 * Emits the official 12-step SQLite table-rebuild sequence (caller disables/re-enables PRAGMA foreign_keys outside transaction).
	 *
	 * @param list<SchemaOperationInterface> $ops
	 * @return list<DdlStatement>
	 */
	private function compileTableRebuild(TableSchema $fromTable, TableSchema $toTable, array $ops): array
	{
		$tableName = $toTable->name;
		$tempTable = '__on_tmp_' . $tableName . '_' . substr(sha1($tableName), 0, 6);
		$hasDestructive = false;
		foreach ($ops as $op) {
			if ($op->isDestructive()) {
				$hasDestructive = true;

				break;
			}
		}

		$statements = $this->compileCreateTableStatements($toTable, $tempTable);

		$commonColumns = array_values(array_intersect(
			array_keys($fromTable->columns),
			array_keys($toTable->columns),
		));

		if ($commonColumns !== []) {
			$quotedCols = $this->quoteIdentifierList($commonColumns);
			$statements[] = new DdlStatement(
				sql: sprintf(
					'INSERT INTO %s (%s) SELECT %s FROM %s',
					$this->quoteTable($tempTable),
					$quotedCols,
					$quotedCols,
					$this->quoteTable($tableName),
				),
				destructive: $hasDestructive,
			);
		}

		$statements[] = new DdlStatement(
			sql: sprintf('DROP TABLE %s', $this->quoteTable($tableName)),
			destructive: $hasDestructive,
		);

		$statements[] = new DdlStatement(
			sql: sprintf(
				'ALTER TABLE %s RENAME TO %s',
				$this->quoteTable($tempTable),
				$this->quoteTable($tableName),
			),
		);

		foreach ($toTable->indexes as $index) {
			$statements[] = new DdlStatement(
				sql: $this->compileCreateIndexSql($tableName, $index->name, $index->columns, $index->unique),
			);
		}

		return $statements;
	}
}
