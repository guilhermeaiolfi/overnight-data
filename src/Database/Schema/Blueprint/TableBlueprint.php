<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Blueprint;

use InvalidArgumentException;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\SchemaNaming;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;

final class TableBlueprint
{
	/** @var array<string, ColumnBlueprint> */
	private array $columns = [];

	/** @var list<string> */
	private array $primaryKey = [];

	/** @var list<array{columns: non-empty-list<string>, name: ?string, unique: bool}> */
	private array $indexes = [];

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
	private array $foreignKeys = [];

	public function __construct(
		private readonly string $tableName,
		private readonly string $tablePrefix = '',
	) {
		if (trim($tableName) === '') {
			throw new InvalidArgumentException('Table name cannot be empty.');
		}
	}

	public function column(string $name, StorageType|string $type): ColumnBlueprint
	{
		$column = ColumnBlueprint::fromType(
			$name,
			$type,
			function (string $colName, bool $unique, ?string $indexName): void {
				$this->index($colName, $indexName, $unique);
			},
		);
		$this->columns[$name] = $column;

		return $column;
	}

	public function id(string $name = 'id'): ColumnBlueprint
	{
		$column = $this->column($name, StorageType::int())->autoIncrement();
		$this->primaryKey([$name]);

		return $column;
	}

	public function bigId(string $name = 'id'): ColumnBlueprint
	{
		$column = $this->column($name, StorageType::bigint())->autoIncrement();
		$this->primaryKey([$name]);

		return $column;
	}

	public function int(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::int());
	}

	public function bigint(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::bigint());
	}

	public function float(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::float());
	}

	public function decimal(string $name, int $precision = 10, int $scale = 2, bool $unsigned = false): ColumnBlueprint
	{
		return $this->column($name, StorageType::decimal($precision, $scale, $unsigned));
	}

	public function bool(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::bool());
	}

	public function string(string $name, ?int $length = 255): ColumnBlueprint
	{
		return $this->column($name, StorageType::string($length));
	}

	public function text(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::text());
	}

	public function binary(string $name, ?int $length = null): ColumnBlueprint
	{
		return $this->column($name, StorageType::binary($length));
	}

	public function date(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::date());
	}

	public function datetime(string $name, ?int $precision = null): ColumnBlueprint
	{
		return $this->column($name, StorageType::datetime($precision));
	}

	public function time(string $name, ?int $precision = null): ColumnBlueprint
	{
		return $this->column($name, StorageType::time($precision));
	}

	public function json(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::json());
	}

	public function uuid(string $name): ColumnBlueprint
	{
		return $this->column($name, StorageType::uuid());
	}

	/**
	 * @param string|list<string> $columns
	 */
	public function primaryKey(string|array $columns): self
	{
		$this->primaryKey = array_values(array_map(
			static fn (string $col): string => $col,
			is_string($columns) ? [$columns] : $columns,
		));

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function index(string|array $columns, ?string $name = null, bool $unique = false): self
	{
		$this->indexes[] = [
			'columns' => self::normalizeColumnList($columns, 'Index'),
			'name' => $name,
			'unique' => $unique,
		];

		return $this;
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 */
	public function unique(string|array $columns, ?string $name = null): self
	{
		return $this->index($columns, $name, true);
	}

	/**
	 * @param string|non-empty-list<string> $columns
	 * @param string|non-empty-list<string> $referencedColumns
	 */
	public function foreignKey(
		string|array $columns,
		string $referencedTable,
		string|array $referencedColumns = ['id'],
		?string $name = null,
		ForeignKeyAction $onDelete = ForeignKeyAction::NO_ACTION,
		ForeignKeyAction $onUpdate = ForeignKeyAction::NO_ACTION,
	): self {
		$this->foreignKeys[] = [
			'columns' => self::normalizeColumnList($columns, 'Foreign key'),
			'referencedTable' => $referencedTable,
			'referencedColumns' => self::normalizeColumnList($referencedColumns, 'Foreign key referenced'),
			'name' => $name,
			'onDelete' => $onDelete,
			'onUpdate' => $onUpdate,
		];

		return $this;
	}

	public function toTableSchema(): TableSchema
	{
		$qualifiedName = SchemaNaming::qualifyTable($this->tableName, $this->tablePrefix);
		$columns = [];
		foreach ($this->columns as $name => $blueprint) {
			$columns[$name] = $blueprint->toColumnSchema();
		}

		$indexes = [];
		foreach ($this->indexes as $entry) {
			$autoNamed = $entry['name'] === null;
			$indexName = $entry['name'] ?? SchemaNaming::indexName($qualifiedName, $entry['columns'], $entry['unique']);
			$indexes[] = new IndexSchema($indexName, $entry['columns'], $entry['unique'], $autoNamed);
		}

		$foreignKeys = [];
		foreach ($this->foreignKeys as $entry) {
			$fkName = $entry['name'] ?? SchemaNaming::foreignKeyName($qualifiedName, $entry['columns']);
			$foreignKeys[] = new ForeignKeySchema(
				name: $fkName,
				columns: $entry['columns'],
				referencedTable: SchemaNaming::qualifyTable($entry['referencedTable'], $this->tablePrefix),
				referencedColumns: $entry['referencedColumns'],
				onDelete: $entry['onDelete'],
				onUpdate: $entry['onUpdate'],
			);
		}

		return new TableSchema(
			name: $qualifiedName,
			columns: $columns,
			primaryKey: $this->primaryKey,
			indexes: $indexes,
			foreignKeys: $foreignKeys,
		);
	}

	/**
	 * @internal
	 * @param string|list<string> $columns
	 * @return non-empty-list<string>
	 */
	public static function normalizeColumnList(string|array $columns, string $label): array
	{
		$list = array_values(array_map(
			static fn (string $col): string => $col,
			is_string($columns) ? [$columns] : $columns,
		));
		if ($list === []) {
			throw new InvalidArgumentException(sprintf('%s requires at least one column.', $label));
		}

		return $list;
	}
}
