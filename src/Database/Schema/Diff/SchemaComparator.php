<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Schema\TypeNormalizer;
use ON\Data\Database\Sql\Dialect\DialectInterface;

final class SchemaComparator
{
	public function compare(
		DatabaseSchema $actual,
		DatabaseSchema $desired,
		?DialectInterface $dialect = null,
		bool $dropUnmanagedTables = false,
	): SchemaDiff {
		$operations = [];
		$warnings = [];

		foreach ($desired->tables as $tableName => $desiredTable) {
			$actualTable = $actual->getTable($tableName);
			if ($actualTable === null) {
				$operations[] = new CreateTable($desiredTable);

				continue;
			}

			$this->diffTable($actualTable, $desiredTable, $dialect, $operations, $warnings);
		}

		if ($dropUnmanagedTables) {
			foreach ($actual->tables as $tableName => $actualTable) {
				if (! $desired->hasTable($tableName)) {
					$operations[] = new DropTable($actualTable);
				}
			}
		}

		return new SchemaDiff(
			operations: $operations,
			fromSchema: $actual,
			toSchema: $desired,
			warnings: $warnings,
		);
	}

	/**
	 * @param list<SchemaOperationInterface> $operations
	 * @param list<string> $warnings
	 */
	private function diffTable(
		TableSchema $actual,
		TableSchema $desired,
		?DialectInterface $dialect,
		array &$operations,
		array &$warnings,
	): void {
		$tableName = $desired->name;
		$droppedColumns = [];
		$addedColumns = [];

		foreach ($desired->columns as $columnName => $desiredColumn) {
			$actualColumn = $actual->getColumn($columnName);
			if ($actualColumn === null) {
				$operations[] = new AddColumn($tableName, $desiredColumn);
				$addedColumns[] = $columnName;

				continue;
			}

			if ($this->columnsDiffer($actualColumn, $desiredColumn, $dialect)) {
				$operations[] = new AlterColumn(
					$tableName,
					$actualColumn,
					$desiredColumn,
					TypeNormalizer::isDestructiveChange($actualColumn, $desiredColumn, $dialect),
				);
			}
		}

		foreach ($actual->columns as $columnName => $actualColumn) {
			if (! $desired->hasColumn($columnName)) {
				$operations[] = new DropColumn($tableName, $actualColumn);
				$droppedColumns[] = $columnName;
			}
		}

		if ($droppedColumns !== [] && $addedColumns !== []) {
			$warnings[] = sprintf(
				'Table "%s" drops [%s] and adds [%s]. If you renamed column(s), replace DROP/ADD with RENAME COLUMN in the migration.',
				$tableName,
				implode(', ', $droppedColumns),
				implode(', ', $addedColumns),
			);
		}

		if ($actual->primaryKey !== $desired->primaryKey) {
			$operations[] = new ChangePrimaryKey(
				$tableName,
				$actual->primaryKey,
				$desired->primaryKey,
				$actual->primaryKeyConstraintName,
			);
		}

		$this->diffForeignKeys($actual, $desired, $operations);
		$this->diffIndexes($actual, $desired, $dialect?->family(), $operations);
	}

	private function columnsDiffer(
		ColumnSchema $actual,
		ColumnSchema $desired,
		?DialectInterface $dialect,
	): bool {
		if (! TypeNormalizer::areTypesEquivalent($actual, $desired, $dialect)) {
			return true;
		}

		if ($actual->nullable !== $desired->nullable) {
			return true;
		}

		if ($actual->autoIncrement !== $desired->autoIncrement) {
			return true;
		}

		return ! TypeNormalizer::areDefaultsEquivalent($actual, $desired, $dialect);
	}

	/**
	 * @param list<SchemaOperationInterface> $operations
	 */
	private function diffForeignKeys(TableSchema $actual, TableSchema $desired, array &$operations): void
	{
		$matchedActual = [];
		$matchedDesired = [];

		foreach ($desired->foreignKeys as $dIndex => $desiredFk) {
			foreach ($actual->foreignKeys as $aIndex => $actualFk) {
				if (isset($matchedActual[$aIndex])) {
					continue;
				}

				if ($desiredFk->sameStructureAs($actualFk)) {
					$matchedActual[$aIndex] = true;
					$matchedDesired[$dIndex] = true;

					break;
				}
			}
		}

		foreach ($actual->foreignKeys as $aIndex => $actualFk) {
			if (! isset($matchedActual[$aIndex])) {
				$operations[] = new DropForeignKey($desired->name, $actualFk);
			}
		}

		foreach ($desired->foreignKeys as $dIndex => $desiredFk) {
			if (! isset($matchedDesired[$dIndex])) {
				$operations[] = new AddForeignKey($desired->name, $desiredFk);
			}
		}
	}

	/**
	 * @param list<SchemaOperationInterface> $operations
	 */
	private function diffIndexes(
		TableSchema $actual,
		TableSchema $desired,
		?DatabaseFamily $family,
		array &$operations,
	): void {
		$matchedActual = [];
		$matchedDesired = [];

		// First match explicitly named desired indexes strictly by name + columns + uniqueness.
		foreach ($desired->indexes as $dIndex => $desiredIdx) {
			if ($desiredIdx->autoNamed) {
				continue;
			}

			foreach ($actual->indexes as $aIndex => $actualIdx) {
				if (isset($matchedActual[$aIndex])) {
					continue;
				}

				if (
					$actualIdx->name === $desiredIdx->name
					&& $actualIdx->columns === $desiredIdx->columns
					&& $actualIdx->unique === $desiredIdx->unique
				) {
					$matchedActual[$aIndex] = true;
					$matchedDesired[$dIndex] = true;

					break;
				}
			}
		}

		// Then match auto-named desired indexes structurally by columns + uniqueness.
		foreach ($desired->indexes as $dIndex => $desiredIdx) {
			if (! $desiredIdx->autoNamed || isset($matchedDesired[$dIndex])) {
				continue;
			}

			foreach ($actual->indexes as $aIndex => $actualIdx) {
				if (isset($matchedActual[$aIndex])) {
					continue;
				}

				if (
					$actualIdx->columns === $desiredIdx->columns
					&& $actualIdx->unique === $desiredIdx->unique
				) {
					$matchedActual[$aIndex] = true;
					$matchedDesired[$dIndex] = true;

					break;
				}
			}
		}

		foreach ($actual->indexes as $aIndex => $actualIdx) {
			if (isset($matchedActual[$aIndex])) {
				continue;
			}

			if ($this->isMySqlForeignKeyBackingIndex($actualIdx, $desired, $family)) {
				continue;
			}

			$operations[] = new DropIndex($desired->name, $actualIdx);
		}

		foreach ($desired->indexes as $dIndex => $desiredIdx) {
			if (! isset($matchedDesired[$dIndex])) {
				$operations[] = new AddIndex($desired->name, $desiredIdx);
			}
		}
	}

	private function isMySqlForeignKeyBackingIndex(
		IndexSchema $actualIdx,
		TableSchema $desired,
		?DatabaseFamily $family,
	): bool {
		if ($family !== DatabaseFamily::MySQL && $family !== DatabaseFamily::MariaDB) {
			return false;
		}

		if ($actualIdx->unique) {
			return false;
		}

		foreach ($desired->foreignKeys as $fk) {
			if (count($fk->columns) < count($actualIdx->columns)) {
				continue;
			}

			if (array_slice($fk->columns, 0, count($actualIdx->columns)) === $actualIdx->columns) {
				return true;
			}
		}

		return false;
	}
}
