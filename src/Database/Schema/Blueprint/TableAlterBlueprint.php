<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Blueprint;

use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Diff\AddColumn;
use ON\Data\Database\Schema\Diff\AddForeignKey;
use ON\Data\Database\Schema\Diff\AddIndex;
use ON\Data\Database\Schema\Diff\AlterColumn;
use ON\Data\Database\Schema\Diff\ChangePrimaryKey;
use ON\Data\Database\Schema\Diff\DropColumn;
use ON\Data\Database\Schema\Diff\DropForeignKey;
use ON\Data\Database\Schema\Diff\DropIndex;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\SchemaNaming;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Database\Schema\TypeNormalizer;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;

final class TableAlterBlueprint
{
	/** @var array<string, ColumnBlueprint> */
	private array $addColumns = [];

	/** @var array<string, ColumnBlueprint> */
	private array $alterColumns = [];

	/** @var list<string> */
	private array $dropColumns = [];

	private bool $hasPrimaryKeyChange = false;

	/** @var list<string> */
	private array $newPrimaryKey = [];

	/** @var list<array{columns: non-empty-list<string>, name: ?string, unique: bool}> */
	private array $addIndexes = [];

	/** @var list<string|array{columns: non-empty-list<string>, unique: bool}> */
	private array $dropIndexes = [];

	/**
	 * @var list<array{
	 *     columns: non-empty-list<string>,
	 *     referencedTable: string,
	 *     referencedColumns: non-empty-list<string>,
	 *     name: ?string,
	 *     onDelete: ForeignKeyAction,
	 *     onUpdate: ForeignKeyAction
	 * }>
	 */
	private array $addForeignKeys = [];

	/** @var list<string|non-empty-list<string>> */
	private array $dropForeignKeys = [];

	public function addColumn(string $name, StorageType|string $type): ColumnBlueprint
	{
		$column = ColumnBlueprint::fromType(
			$name,
			$type,
			function (string $colName, bool $unique, ?string $indexName): void {
				$this->addIndex($colName, $indexName, $unique);
			},
		);
		$this->addColumns[$name] = $column;

		return $column;
	}

	public function alterColumn(string $name, StorageType|string $type): ColumnBlueprint
	{
		$column = ColumnBlueprint::fromType($name, $type);
		$this->alterColumns[$name] = $column;

		return $column;
	}

	public function dropColumn(string $name): self
	{
		$this->dropColumns[] = $name;

		return $this;
	}

	/**
	 * @param string|list<string> $columns
	 */
	public function changePrimaryKey(string|array $columns): self
	{
		$this->hasPrimaryKeyChange = true;
		$this->newPrimaryKey = array_values(array_map(
			static fn (string $col): string => $col,
			is_string($columns) ? [$columns] : $columns,
		));

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function addIndex(string|array $columns, ?string $name = null, bool $unique = false): self
	{
		$this->addIndexes[] = [
			'columns' => TableBlueprint::normalizeColumnList($columns, 'Index'),
			'name' => $name,
			'unique' => $unique,
		];

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function addUnique(string|array $columns, ?string $name = null): self
	{
		return $this->addIndex($columns, $name, true);
	}

	public function dropIndex(string $name): self
	{
		$this->dropIndexes[] = $name;

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function dropIndexOn(string|array $columns, bool $unique = false): self
	{
		$this->dropIndexes[] = [
			'columns' => TableBlueprint::normalizeColumnList($columns, 'Index'),
			'unique' => $unique,
		];

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 * @param string|non-empty-list<string> $referencedColumns
	 */
	public function addForeignKey(
		string|array $columns,
		string $referencedTable,
		string|array $referencedColumns = ['id'],
		?string $name = null,
		ForeignKeyAction $onDelete = ForeignKeyAction::NO_ACTION,
		ForeignKeyAction $onUpdate = ForeignKeyAction::NO_ACTION,
	): self {
		$this->addForeignKeys[] = [
			'columns' => TableBlueprint::normalizeColumnList($columns, 'Foreign key'),
			'referencedTable' => $referencedTable,
			'referencedColumns' => TableBlueprint::normalizeColumnList($referencedColumns, 'Foreign key referenced'),
			'name' => $name,
			'onDelete' => $onDelete,
			'onUpdate' => $onUpdate,
		];

		return $this;
	}

	public function dropForeignKey(string $name): self
	{
		$this->dropForeignKeys[] = $name;

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function dropForeignKeyOn(string|array $columns): self
	{
		$this->dropForeignKeys[] = TableBlueprint::normalizeColumnList($columns, 'Foreign key');

		return $this;
	}

	public function toDiff(TableSchema $fromTable, DialectInterface $dialect, string $tablePrefix = ''): SchemaDiff
	{
		$tableName = $fromTable->name;
		$operations = [];
		$columns = $fromTable->columns;
		$indexes = $fromTable->indexes;
		$foreignKeys = $fromTable->foreignKeys;
		$primaryKey = $fromTable->primaryKey;

		foreach ($this->dropForeignKeys as $target) {
			$matched = $this->findAndRemoveForeignKey($foreignKeys, $target);
			if ($matched === null) {
				$label = is_array($target) ? '(' . implode(', ', $target) . ')' : $target;

				throw new SchemaException(sprintf('Foreign key "%s" does not exist on table "%s".', $label, $tableName));
			}

			$operations[] = new DropForeignKey($tableName, $matched);
		}

		foreach ($this->dropIndexes as $target) {
			$matched = $this->findAndRemoveIndex($indexes, $target);
			if ($matched === null) {
				$label = is_array($target) ? '(' . implode(', ', $target['columns']) . ')' : $target;

				throw new SchemaException(sprintf('Index "%s" does not exist on table "%s".', $label, $tableName));
			}

			$operations[] = new DropIndex($tableName, $matched);
		}

		foreach ($this->dropColumns as $colName) {
			$existing = $columns[$colName] ?? null;
			if ($existing === null) {
				throw new SchemaException(sprintf('Column "%s.%s" does not exist.', $tableName, $colName));
			}

			unset($columns[$colName]);
			$operations[] = new DropColumn($tableName, $existing);
		}

		foreach ($this->alterColumns as $colName => $blueprint) {
			$existing = $columns[$colName] ?? null;
			if ($existing === null) {
				throw new SchemaException(sprintf('Cannot alter missing column "%s.%s".', $tableName, $colName));
			}

			$updated = $blueprint->toColumnSchema();
			$columns[$colName] = $updated;
			$operations[] = new AlterColumn(
				$tableName,
				$existing,
				$updated,
				TypeNormalizer::isDestructiveChange($existing, $updated, $dialect),
			);
		}

		foreach ($this->addColumns as $colName => $blueprint) {
			if (isset($columns[$colName])) {
				throw new SchemaException(sprintf('Column "%s.%s" already exists.', $tableName, $colName));
			}

			$added = $blueprint->toColumnSchema();
			$columns[$colName] = $added;
			$operations[] = new AddColumn($tableName, $added);
		}

		if ($this->hasPrimaryKeyChange) {
			$operations[] = new ChangePrimaryKey(
				$tableName,
				$primaryKey,
				$this->newPrimaryKey,
				$fromTable->primaryKeyConstraintName,
			);
			$primaryKey = $this->newPrimaryKey;
		}

		foreach ($this->addIndexes as $entry) {
			$autoNamed = $entry['name'] === null;
			$indexName = $entry['name'] ?? SchemaNaming::indexName($tableName, $entry['columns'], $entry['unique']);
			$index = new IndexSchema($indexName, $entry['columns'], $entry['unique'], $autoNamed);
			$indexes[] = $index;
			$operations[] = new AddIndex($tableName, $index);
		}

		foreach ($this->addForeignKeys as $entry) {
			$fkName = $entry['name'] ?? SchemaNaming::foreignKeyName($tableName, $entry['columns']);
			$fk = new ForeignKeySchema(
				name: $fkName,
				columns: $entry['columns'],
				referencedTable: SchemaNaming::qualifyTable($entry['referencedTable'], $tablePrefix),
				referencedColumns: $entry['referencedColumns'],
				onDelete: $entry['onDelete'],
				onUpdate: $entry['onUpdate'],
			);
			$foreignKeys[] = $fk;
			$operations[] = new AddForeignKey($tableName, $fk);
		}

		$toTable = new TableSchema(
			name: $tableName,
			columns: $columns,
			primaryKey: $primaryKey,
			indexes: $indexes,
			foreignKeys: $foreignKeys,
			primaryKeyConstraintName: $fromTable->primaryKeyConstraintName,
		);

		return new SchemaDiff(
			operations: $operations,
			fromSchema: new DatabaseSchema([$tableName => $fromTable]),
			toSchema: new DatabaseSchema([$tableName => $toTable]),
		);
	}

	/**
	 * @param list<IndexSchema> $indexes
	 * @param string|array{columns: non-empty-list<string>, unique: bool} $target
	 */
	private function findAndRemoveIndex(array &$indexes, string|array $target): ?IndexSchema
	{
		foreach ($indexes as $i => $index) {
			$matches = is_string($target)
				? $index->name === $target
				: ($index->columns === $target['columns'] && $index->unique === $target['unique']);
			if ($matches) {
				unset($indexes[$i]);
				$indexes = array_values($indexes);

				return $index;
			}
		}

		return null;
	}

	/**
	 * @param list<ForeignKeySchema> $foreignKeys
	 * @param string|non-empty-list<string> $target
	 */
	private function findAndRemoveForeignKey(array &$foreignKeys, string|array $target): ?ForeignKeySchema
	{
		foreach ($foreignKeys as $i => $fk) {
			$matches = is_string($target)
				? $fk->name === $target
				: $fk->columns === $target;
			if ($matches) {
				unset($foreignKeys[$i]);
				$foreignKeys = array_values($foreignKeys);

				return $fk;
			}
		}

		return null;
	}
}
