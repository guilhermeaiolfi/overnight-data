<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

use ON\Data\Database\DatabaseFamily;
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
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Schema\TypeNormalizer;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;

final class PostgresDdlCompiler extends AbstractDdlCompiler
{
	public function compile(SchemaDiff $diff): DdlPlan
	{
		if ($diff->isEmpty()) {
			return new DdlPlan(warnings: $diff->warnings);
		}

		$creates = [];
		$drops = [];
		$dropFks = [];
		$dropIndexes = [];
		$dropPks = [];
		$dropCols = [];
		$alterCols = [];
		$addCols = [];
		$addPks = [];
		$addIndexes = [];
		$addFks = [];

		foreach ($diff->operations as $op) {
			match (true) {
				$op instanceof CreateTable => $creates[] = $op,
				$op instanceof DropTable => $drops[] = $op,
				$op instanceof DropForeignKey => $dropFks[] = $op,
				$op instanceof DropIndex => $dropIndexes[] = $op,
				$op instanceof DropColumn => $dropCols[] = $op,
				$op instanceof AlterColumn => $alterCols[] = $op,
				$op instanceof AddColumn => $addCols[] = $op,
				$op instanceof AddIndex => $addIndexes[] = $op,
				$op instanceof AddForeignKey => $addFks[] = $op,
				default => null,
			};

			if ($op instanceof ChangePrimaryKey) {
				if ($op->from !== []) {
					$dropPks[] = $op;
				}
				if ($op->to !== []) {
					$addPks[] = $op;
				}
			}
		}

		$statements = [];

		foreach ($dropFks as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s DROP CONSTRAINT %s',
					$this->quoteTable($op->table),
					$this->quoteIdentifier($op->foreignKey->name),
				),
			);
		}

		$orderedDrops = $this->orderDropTables($drops);
		$dropTableNames = [];
		foreach ($orderedDrops as $drop) {
			$dropTableNames[$drop->table->name] = true;
		}
		foreach ($orderedDrops as $drop) {
			foreach ($drop->table->foreignKeys as $fk) {
				if (isset($dropTableNames[$fk->referencedTable]) && $fk->referencedTable !== $drop->table->name) {
					$refIdx = array_search($fk->referencedTable, array_map(static fn (DropTable $d): string => $d->table->name, $orderedDrops), true);
					$selfIdx = array_search($drop->table->name, array_map(static fn (DropTable $d): string => $d->table->name, $orderedDrops), true);
					if ($refIdx !== false && $selfIdx !== false && $refIdx < $selfIdx) {
						$statements[] = new DdlStatement(
							sql: sprintf(
								'ALTER TABLE %s DROP CONSTRAINT %s',
								$this->quoteTable($drop->table->name),
								$this->quoteIdentifier($fk->name),
							),
						);
					}
				}
			}
		}

		foreach ($orderedDrops as $drop) {
			$statements[] = new DdlStatement(
				sql: sprintf('DROP TABLE %s', $this->quoteTable($drop->table->name)),
				destructive: true,
			);
		}

		['ordered' => $orderedCreates, 'deferredForeignKeys' => $deferredFks] = $this->orderCreateTables($creates);
		$skipMap = [];
		foreach ($deferredFks as $entry) {
			$fk = $entry['foreignKey'];
			$skipMap[$entry['table'] . '|' . $fk->name . '|' . $fk->signature()] = $fk;
		}

		foreach ($orderedCreates as $create) {
			foreach ($this->compileCreateTableStatements($create->table, $skipMap) as $stmt) {
				$statements[] = $stmt;
			}
		}

		foreach ($dropIndexes as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf('DROP INDEX %s', $this->quoteIndexForTable($op->table, $op->index->name)),
			);
		}

		foreach ($dropPks as $op) {
			$baseTable = $this->unqualifiedTable($op->table);
			$constraintName = $op->constraintName ?? ($baseTable . '_pkey');
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s DROP CONSTRAINT %s',
					$this->quoteTable($op->table),
					$this->quoteIdentifier($constraintName),
				),
				destructive: true,
			);
		}

		foreach ($dropCols as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s DROP COLUMN %s',
					$this->quoteTable($op->table),
					$this->quoteIdentifier($op->column->name),
				),
				destructive: true,
			);
		}

		foreach ($alterCols as $op) {
			foreach ($this->compileAlterColumn($op) as $stmt) {
				$statements[] = $stmt;
			}
		}

		foreach ($addCols as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ADD COLUMN %s',
					$this->quoteTable($op->table),
					$this->compileColumnDefinition($op->column),
				),
			);
		}

		foreach ($addPks as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ADD PRIMARY KEY (%s)',
					$this->quoteTable($op->table),
					$this->quoteIdentifierList($op->to),
				),
			);
		}

		foreach ($addIndexes as $op) {
			$statements[] = new DdlStatement(
				sql: $this->compileCreateIndexSql($op->table, $op->index->name, $op->index->columns, $op->index->unique),
			);
		}

		foreach ($deferredFks as $entry) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ADD %s',
					$this->quoteTable($entry['table']),
					$this->compileForeignKeyConstraint($entry['foreignKey']),
				),
			);
		}

		foreach ($addFks as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ADD %s',
					$this->quoteTable($op->table),
					$this->compileForeignKeyConstraint($op->foreignKey),
				),
			);
		}

		return new DdlPlan(
			statements: $statements,
			requiresForeignKeysDisabled: false,
			warnings: $diff->warnings,
		);
	}

	protected function formatBooleanLiteral(bool $value): string
	{
		return $value ? 'TRUE' : 'FALSE';
	}

	/**
	 * @param array<string, ForeignKeySchema> $skipKeys
	 * @return list<DdlStatement>
	 */
	private function compileCreateTableStatements(TableSchema $table, array $skipKeys): array
	{
		$clauses = [];
		foreach ($table->columns as $column) {
			$clauses[] = $this->compileColumnDefinition($column);
		}

		if ($table->primaryKey !== []) {
			$clauses[] = sprintf('PRIMARY KEY (%s)', $this->quoteIdentifierList($table->primaryKey));
		}

		foreach ($this->filterInlineForeignKeys($table, $skipKeys) as $fkClause) {
			$clauses[] = $fkClause;
		}

		$statements = [
			new DdlStatement(
				sql: sprintf(
					"CREATE TABLE %s (\n\t%s\n)",
					$this->quoteTable($table->name),
					implode(",\n\t", $clauses),
				),
			),
		];

		foreach ($table->indexes as $index) {
			$statements[] = new DdlStatement(
				sql: $this->compileCreateIndexSql($table->name, $index->name, $index->columns, $index->unique),
			);
		}

		return $statements;
	}

	private function compileColumnDefinition(ColumnSchema $column): string
	{
		$parts = [
			$this->quoteIdentifier($column->name),
			$this->compileColumnType($column),
		];

		if ($column->autoIncrement) {
			$parts[] = 'GENERATED BY DEFAULT AS IDENTITY';
		}

		$parts[] = $column->nullable ? 'NULL' : 'NOT NULL';

		if (! $column->autoIncrement && $column->hasDefault) {
			$parts[] = 'DEFAULT ' . $this->formatDefaultLiteral($column->default, $column);
		}

		return implode(' ', $parts);
	}

	/**
	 * @return list<DdlStatement>
	 */
	private function compileAlterColumn(AlterColumn $op): array
	{
		$tableSql = $this->quoteTable($op->table);
		$colSql = $this->quoteIdentifier($op->to->name);
		$statements = [];

		if (! TypeNormalizer::areTypesEquivalent($op->from, $op->to, $this->dialect)) {
			$targetType = $this->compileColumnType($op->to);
			$fromType = $op->from->storageType ?? TypeNormalizer::parseStorageType(DatabaseFamily::PostgreSQL, $op->from->rawType ?? '');
			$toType = $op->to->storageType ?? TypeNormalizer::parseStorageType(DatabaseFamily::PostgreSQL, $op->to->rawType ?? '');
			$using = $this->requiresExplicitUsingCast($fromType, $toType)
				? sprintf(' USING %s::%s', $colSql, $targetType)
				: '';

			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ALTER COLUMN %s TYPE %s%s',
					$tableSql,
					$colSql,
					$targetType,
					$using,
				),
				destructive: $op->destructive,
			);
		}

		if ($op->from->autoIncrement && ! $op->to->autoIncrement) {
			$statements[] = new DdlStatement(
				sql: sprintf('ALTER TABLE %s ALTER COLUMN %s DROP IDENTITY IF EXISTS', $tableSql, $colSql),
			);
		}

		if (! TypeNormalizer::areDefaultsEquivalent($op->from, $op->to, $this->dialect)) {
			if (! $op->to->autoIncrement && $op->to->hasDefault) {
				$statements[] = new DdlStatement(
					sql: sprintf(
						'ALTER TABLE %s ALTER COLUMN %s SET DEFAULT %s',
						$tableSql,
						$colSql,
						$this->formatDefaultLiteral($op->to->default, $op->to),
					),
				);
			} elseif ($op->from->hasDefault) {
				$statements[] = new DdlStatement(
					sql: sprintf('ALTER TABLE %s ALTER COLUMN %s DROP DEFAULT', $tableSql, $colSql),
				);
			}
		}

		if (! $op->from->autoIncrement && $op->to->autoIncrement) {
			$statements[] = new DdlStatement(
				sql: sprintf('ALTER TABLE %s ALTER COLUMN %s ADD GENERATED BY DEFAULT AS IDENTITY', $tableSql, $colSql),
			);
		}

		if ($op->from->nullable !== $op->to->nullable) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ALTER COLUMN %s %s',
					$tableSql,
					$colSql,
					$op->to->nullable ? 'DROP NOT NULL' : 'SET NOT NULL',
				),
				destructive: ! $op->to->nullable,
			);
		}

		return $statements;
	}

	private function quoteIndexForTable(string $table, string $indexName): string
	{
		if (! str_contains($table, '.')) {
			return $this->quoteIdentifier($indexName);
		}

		$parts = explode('.', $table);
		array_pop($parts);
		$parts[] = $indexName;

		return implode('.', array_map($this->quoteIdentifier(...), $parts));
	}

	private function unqualifiedTable(string $table): string
	{
		if (! str_contains($table, '.')) {
			return $table;
		}

		$parts = explode('.', $table);

		return (string) end($parts);
	}

	private function requiresExplicitUsingCast(?StorageType $from, ?StorageType $to): bool
	{
		if ($from === null || $to === null) {
			return true;
		}

		if ($from->kind === $to->kind) {
			return false;
		}

		$numeric = [StorageTypeKind::INT, StorageTypeKind::BIGINT, StorageTypeKind::FLOAT, StorageTypeKind::DECIMAL];
		$string = [StorageTypeKind::STRING, StorageTypeKind::TEXT];
		$temporal = [StorageTypeKind::DATE, StorageTypeKind::DATETIME, StorageTypeKind::TIME];

		if (in_array($from->kind, $numeric, true) && (in_array($to->kind, $numeric, true) || in_array($to->kind, $string, true))) {
			return false;
		}

		if (in_array($from->kind, $string, true) && in_array($to->kind, $string, true)) {
			return false;
		}

		if (in_array($from->kind, $temporal, true) && in_array($to->kind, $string, true)) {
			return false;
		}

		return ! ($from->kind === StorageTypeKind::DATE && $to->kind === StorageTypeKind::DATETIME);
	}
}
