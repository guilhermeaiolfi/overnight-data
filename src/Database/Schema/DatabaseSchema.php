<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

final readonly class DatabaseSchema
{
	/**
	 * @param array<string, TableSchema> $tables
	 */
	public function __construct(
		public array $tables = [],
	) {
	}

	public function hasTable(string $name): bool
	{
		return isset($this->tables[$name]);
	}

	public function getTable(string $name): ?TableSchema
	{
		return $this->tables[$name] ?? null;
	}

	/**
	 * @return list<string>
	 */
	public function tableNames(): array
	{
		return array_keys($this->tables);
	}

	public function withTablePrefix(string $tablePrefix): self
	{
		if ($tablePrefix === '') {
			return $this;
		}

		return $this->mapTableNames(
			static fn (string $table): string => SchemaNaming::qualifyTable($table, $tablePrefix),
		);
	}

	public function stripTablePrefix(string $tablePrefix): self
	{
		if ($tablePrefix === '') {
			return $this;
		}

		return $this->mapTableNames(
			static fn (string $table): string => self::unqualifyPrefix($table, $tablePrefix),
		);
	}

	/**
	 * @param callable(string): string $mapper
	 */
	private function mapTableNames(callable $mapper): self
	{
		$mapped = [];
		foreach ($this->tables as $table) {
			$name = $mapper($table->name);
			$foreignKeys = array_map(
				static fn (ForeignKeySchema $fk): ForeignKeySchema => new ForeignKeySchema(
					name: $fk->name,
					columns: $fk->columns,
					referencedTable: $mapper($fk->referencedTable),
					referencedColumns: $fk->referencedColumns,
					onDelete: $fk->onDelete,
					onUpdate: $fk->onUpdate,
				),
				$table->foreignKeys,
			);

			$mapped[$name] = new TableSchema(
				name: $name,
				columns: $table->columns,
				primaryKey: $table->primaryKey,
				indexes: $table->indexes,
				foreignKeys: $foreignKeys,
				primaryKeyConstraintName: $table->primaryKeyConstraintName,
			);
		}

		return new self($mapped);
	}

	/**
	 * @return array{tables: list<array<string, mixed>>}
	 */
	public function toArray(): array
	{
		$tables = $this->tables;
		ksort($tables);

		return [
			'tables' => array_values(array_map(
				static fn (TableSchema $table): array => $table->toArray(),
				$tables,
			)),
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$tables = [];
		foreach ((array) ($data['tables'] ?? []) as $tableData) {
			if (is_array($tableData)) {
				$table = TableSchema::fromArray($tableData);
				$tables[$table->name] = $table;
			}
		}

		return new self($tables);
	}

	private static function unqualifyPrefix(string $table, string $tablePrefix): string
	{
		if (! str_contains($table, '.')) {
			return str_starts_with($table, $tablePrefix)
				? substr($table, strlen($tablePrefix))
				: $table;
		}

		$parts = explode('.', $table);
		$last = array_key_last($parts);
		if (str_starts_with($parts[$last], $tablePrefix)) {
			$parts[$last] = substr($parts[$last], strlen($tablePrefix));
		}

		return implode('.', $parts);
	}
}
