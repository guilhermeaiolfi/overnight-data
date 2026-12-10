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
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Definition\Field\SqlDefault;

final class MySqlDdlCompiler extends AbstractDdlCompiler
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
				$op instanceof ChangePrimaryKey => ($op->from !== [] ? $dropPks[] = $op : null)
					?? ($op->to !== [] ? $addPks[] = $op : null),
				$op instanceof AddIndex => $addIndexes[] = $op,
				$op instanceof AddForeignKey => $addFks[] = $op,
				default => null,
			};

			// Ensure ChangePrimaryKey with both non-empty from & to registers both drop and add.
			if ($op instanceof ChangePrimaryKey && $op->from !== [] && $op->to !== []) {
				$addPks[] = $op;
			}
		}

		$statements = [];

		foreach ($dropFks as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s DROP FOREIGN KEY %s',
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
		// Break FK cycles among dropped tables by dropping FKs first if needed.
		foreach ($orderedDrops as $drop) {
			foreach ($drop->table->foreignKeys as $fk) {
				if (isset($dropTableNames[$fk->referencedTable]) && $fk->referencedTable !== $drop->table->name) {
					// If referenced table appears earlier in drop order, a cycle existed.
					$refIdx = array_search($fk->referencedTable, array_map(static fn (DropTable $d): string => $d->table->name, $orderedDrops), true);
					$selfIdx = array_search($drop->table->name, array_map(static fn (DropTable $d): string => $d->table->name, $orderedDrops), true);
					if ($refIdx !== false && $selfIdx !== false && $refIdx < $selfIdx) {
						$statements[] = new DdlStatement(
							sql: sprintf(
								'ALTER TABLE %s DROP FOREIGN KEY %s',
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
				sql: sprintf(
					'ALTER TABLE %s DROP INDEX %s',
					$this->quoteTable($op->table),
					$this->quoteIdentifier($op->index->name),
				),
			);
		}

		foreach ($dropPks as $op) {
			$fromTable = $diff->fromSchema->getTable($op->table);
			if ($fromTable !== null) {
				foreach ($op->from as $pkColumnName) {
					$oldCol = $fromTable->getColumn($pkColumnName);
					if ($oldCol !== null && $oldCol->autoIncrement) {
						$withoutAutoIncrement = new ColumnSchema(
							name: $oldCol->name,
							storageType: $oldCol->storageType,
							rawType: $oldCol->rawType,
							nullable: $oldCol->nullable,
							hasDefault: $oldCol->hasDefault,
							default: $oldCol->default,
							autoIncrement: false,
						);
						$statements[] = new DdlStatement(
							sql: sprintf(
								'ALTER TABLE %s MODIFY COLUMN %s',
								$this->quoteTable($op->table),
								$this->compileColumnDefinition($withoutAutoIncrement),
							),
						);
					}
				}
			}

			$statements[] = new DdlStatement(
				sql: sprintf('ALTER TABLE %s DROP PRIMARY KEY', $this->quoteTable($op->table)),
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

		$deferredAutoIncrementAlters = [];
		$tablesAddingPk = [];
		foreach ($addPks as $pkOp) {
			$tablesAddingPk[$pkOp->table] = true;
		}

		foreach ($alterCols as $op) {
			if ($op->to->autoIncrement && isset($tablesAddingPk[$op->table])) {
				$deferredAutoIncrementAlters[] = $op;

				continue;
			}

			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s MODIFY COLUMN %s',
					$this->quoteTable($op->table),
					$this->compileColumnDefinition($op->to),
				),
				destructive: $op->destructive,
			);
		}

		foreach ($addCols as $op) {
			if ($op->column->autoIncrement && isset($tablesAddingPk[$op->table])) {
				$withoutAutoIncrement = new ColumnSchema(
					name: $op->column->name,
					storageType: $op->column->storageType,
					rawType: $op->column->rawType,
					nullable: $op->column->nullable,
					hasDefault: $op->column->hasDefault,
					default: $op->column->default,
					autoIncrement: false,
				);
				$statements[] = new DdlStatement(
					sql: sprintf(
						'ALTER TABLE %s ADD COLUMN %s',
						$this->quoteTable($op->table),
						$this->compileColumnDefinition($withoutAutoIncrement),
					),
				);
				$deferredAutoIncrementAlters[] = new AlterColumn($op->table, $withoutAutoIncrement, $op->column, false);

				continue;
			}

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

		foreach ($deferredAutoIncrementAlters as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s MODIFY COLUMN %s',
					$this->quoteTable($op->table),
					$this->compileColumnDefinition($op->to),
				),
				destructive: $op->destructive,
			);
		}

		foreach ($addIndexes as $op) {
			$statements[] = new DdlStatement(
				sql: sprintf(
					'ALTER TABLE %s ADD %sINDEX %s (%s)',
					$this->quoteTable($op->table),
					$op->index->unique ? 'UNIQUE ' : '',
					$this->quoteIdentifier($op->index->name),
					$this->quoteIdentifierList($op->index->columns),
				),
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

		foreach ($table->indexes as $index) {
			$clauses[] = sprintf(
				'%sKEY %s (%s)',
				$index->unique ? 'UNIQUE ' : '',
				$this->quoteIdentifier($index->name),
				$this->quoteIdentifierList($index->columns),
			);
		}

		foreach ($this->filterInlineForeignKeys($table, $skipKeys) as $fkClause) {
			$clauses[] = $fkClause;
		}

		return [
			new DdlStatement(
				sql: sprintf(
					"CREATE TABLE %s (\n\t%s\n)",
					$this->quoteTable($table->name),
					implode(",\n\t", $clauses),
				),
			),
		];
	}

	private function compileColumnDefinition(ColumnSchema $column): string
	{
		$parts = [
			$this->quoteIdentifier($column->name),
			$this->compileColumnType($column),
			$column->nullable ? 'NULL' : 'NOT NULL',
		];

		if ($column->autoIncrement) {
			$parts[] = 'AUTO_INCREMENT';
		} elseif ($column->hasDefault) {
			$defaultSql = $column->default instanceof SqlDefault
				? $column->default->expression
				: $this->formatDefaultLiteral($column->default, $column);
			$parts[] = 'DEFAULT ' . $defaultSql;
		}

		return implode(' ', $parts);
	}
}
