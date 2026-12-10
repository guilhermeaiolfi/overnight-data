<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\Diff\CreateTable;
use ON\Data\Database\Schema\Diff\DropTable;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Field\SqlDefault;

abstract class AbstractDdlCompiler implements DdlCompilerInterface
{
	public function __construct(
		protected readonly DialectInterface $dialect,
	) {
	}

	protected function quoteTable(string $table): string
	{
		return $this->dialect->quoteTable($table, '');
	}

	protected function quoteIdentifier(string $identifier): string
	{
		return $this->dialect->quoteIdentifier($identifier);
	}

	/**
	 * @param list<string> $identifiers
	 */
	protected function quoteIdentifierList(array $identifiers): string
	{
		return implode(', ', array_map($this->quoteIdentifier(...), $identifiers));
	}

	protected function compileColumnType(ColumnSchema $column): string
	{
		return $column->storageType !== null
			? $this->dialect->compileStorageType($column->storageType)
			: (string) $column->rawType;
	}

	protected function formatBooleanLiteral(bool $value): string
	{
		return $value ? '1' : '0';
	}

	protected function formatDefaultLiteral(mixed $value, ColumnSchema $column): string
	{
		if ($value === null) {
			return 'NULL';
		}

		if ($value instanceof SqlDefault) {
			return $value->expression;
		}

		if (is_bool($value)) {
			return $this->formatBooleanLiteral($value);
		}

		if (is_int($value) || is_float($value)) {
			return (string) $value;
		}

		if (is_string($value)) {
			return "'" . str_replace("'", "''", $value) . "'";
		}

		throw new SchemaException(sprintf(
			'Unsupported default value type "%s" for column "%s".',
			get_debug_type($value),
			$column->name,
		));
	}

	/**
	 * @param list<CreateTable> $creates
	 * @return array{
	 *     ordered: list<CreateTable>,
	 *     deferredForeignKeys: list<array{table: string, foreignKey: ForeignKeySchema}>
	 * }
	 */
	protected function orderCreateTables(array $creates): array
	{
		/** @var array<string, CreateTable> $byTable */
		$byTable = [];
		foreach ($creates as $create) {
			$byTable[$create->table->name] = $create;
		}

		$ordered = [];
		$state = []; // 1 = visiting, 2 = visited
		$deferredForeignKeys = [];
		$deferredSignatures = [];

		$visit = function (string $tableName) use (
			&$visit,
			&$byTable,
			&$ordered,
			&$state,
			&$deferredForeignKeys,
			&$deferredSignatures,
		): void {
			if (($state[$tableName] ?? 0) === 2) {
				return;
			}

			$state[$tableName] = 1;
			$create = $byTable[$tableName];

			foreach ($create->table->foreignKeys as $fk) {
				$ref = $fk->referencedTable;
				if ($ref === $tableName || ! isset($byTable[$ref])) {
					continue;
				}

				$refState = $state[$ref] ?? 0;
				if ($refState === 1) {
					$sig = $tableName . '|' . $fk->name . '|' . $fk->signature();
					if (! isset($deferredSignatures[$sig])) {
						$deferredSignatures[$sig] = true;
						$deferredForeignKeys[] = ['table' => $tableName, 'foreignKey' => $fk];
					}

					continue;
				}

				if ($refState === 0) {
					$visit($ref);
				}
			}

			$state[$tableName] = 2;
			$ordered[] = $create;
		};

		foreach (array_keys($byTable) as $tableName) {
			if (($state[$tableName] ?? 0) === 0) {
				$visit($tableName);
			}
		}

		return [
			'ordered' => $ordered,
			'deferredForeignKeys' => $deferredForeignKeys,
		];
	}

	/**
	 * @param list<DropTable> $drops
	 * @return list<DropTable>
	 */
	protected function orderDropTables(array $drops): array
	{
		/** @var array<string, DropTable> $byTable */
		$byTable = [];
		foreach ($drops as $drop) {
			$byTable[$drop->table->name] = $drop;
		}

		$ordered = [];
		$state = [];

		$visit = function (string $tableName) use (&$visit, &$byTable, &$ordered, &$state): void {
			if (($state[$tableName] ?? 0) === 2) {
				return;
			}

			$state[$tableName] = 1;

			// Drop any table that references $tableName before dropping $tableName itself.
			foreach ($byTable as $candidateName => $candidateDrop) {
				if ($candidateName === $tableName) {
					continue;
				}

				foreach ($candidateDrop->table->foreignKeys as $fk) {
					if ($fk->referencedTable === $tableName && ($state[$candidateName] ?? 0) === 0) {
						$visit($candidateName);
					}
				}
			}

			$state[$tableName] = 2;
			$ordered[] = $byTable[$tableName];
		};

		foreach (array_keys($byTable) as $tableName) {
			if (($state[$tableName] ?? 0) === 0) {
				$visit($tableName);
			}
		}

		return $ordered;
	}

	protected function compileForeignKeyConstraint(ForeignKeySchema $fk): string
	{
		return sprintf(
			'CONSTRAINT %s FOREIGN KEY (%s) REFERENCES %s (%s) ON DELETE %s ON UPDATE %s',
			$this->quoteIdentifier($fk->name),
			$this->quoteIdentifierList($fk->columns),
			$this->quoteTable($fk->referencedTable),
			$this->quoteIdentifierList($fk->referencedColumns),
			$fk->onDelete->value,
			$fk->onUpdate->value,
		);
	}

	protected function compileCreateIndexSql(string $table, string $name, array $columns, bool $unique): string
	{
		return sprintf(
			'CREATE %sINDEX %s ON %s (%s)',
			$unique ? 'UNIQUE ' : '',
			$this->quoteIdentifier($name),
			$this->quoteTable($table),
			$this->quoteIdentifierList($columns),
		);
	}

	/**
	 * @param array<string, ForeignKeySchema> $skipKeys
	 * @return list<string>
	 */
	protected function filterInlineForeignKeys(TableSchema $table, array $skipKeys): array
	{
		$clauses = [];
		foreach ($table->foreignKeys as $fk) {
			if (isset($skipKeys[$table->name . '|' . $fk->name . '|' . $fk->signature()])) {
				continue;
			}

			$clauses[] = $this->compileForeignKeyConstraint($fk);
		}

		return $clauses;
	}
}
