<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use InvalidArgumentException;

final readonly class TableSchema
{
	/**
	 * @param array<string, ColumnSchema> $columns
	 * @param list<string> $primaryKey
	 * @param list<IndexSchema> $indexes
	 * @param list<ForeignKeySchema> $foreignKeys
	 */
	public function __construct(
		public string $name,
		public array $columns,
		public array $primaryKey = [],
		public array $indexes = [],
		public array $foreignKeys = [],
		public ?string $primaryKeyConstraintName = null,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Table name cannot be empty.');
		}
	}

	public function hasColumn(string $name): bool
	{
		return isset($this->columns[$name]);
	}

	public function getColumn(string $name): ?ColumnSchema
	{
		return $this->columns[$name] ?? null;
	}

	public function isSingleAutoIncrementPk(string $column): bool
	{
		return count($this->primaryKey) === 1
			&& $this->primaryKey[0] === $column
			&& ($this->columns[$column]->autoIncrement ?? false);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		$data = [
			'name' => $this->name,
			'columns' => array_values(array_map(
				static fn (ColumnSchema $column): array => $column->toArray(),
				$this->columns,
			)),
			'primaryKey' => $this->primaryKey,
			'indexes' => array_values(array_map(
				static fn (IndexSchema $index): array => $index->toArray(),
				$this->indexes,
			)),
			'foreignKeys' => array_values(array_map(
				static fn (ForeignKeySchema $fk): array => $fk->toArray(),
				$this->foreignKeys,
			)),
		];

		if ($this->primaryKeyConstraintName !== null) {
			$data['primaryKeyConstraintName'] = $this->primaryKeyConstraintName;
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$columns = [];
		foreach ((array) ($data['columns'] ?? []) as $colData) {
			if (is_array($colData)) {
				$column = ColumnSchema::fromArray($colData);
				$columns[$column->name] = $column;
			}
		}

		$indexes = [];
		foreach ((array) ($data['indexes'] ?? []) as $idxData) {
			if (is_array($idxData)) {
				$indexes[] = IndexSchema::fromArray($idxData);
			}
		}

		$foreignKeys = [];
		foreach ((array) ($data['foreignKeys'] ?? []) as $fkData) {
			if (is_array($fkData)) {
				$foreignKeys[] = ForeignKeySchema::fromArray($fkData);
			}
		}

		return new self(
			name: (string) ($data['name'] ?? ''),
			columns: $columns,
			primaryKey: array_values(array_map(static fn (mixed $col): string => (string) $col, (array) ($data['primaryKey'] ?? []))),
			indexes: $indexes,
			foreignKeys: $foreignKeys,
			primaryKeyConstraintName: is_string($data['primaryKeyConstraintName'] ?? null)
				? $data['primaryKeyConstraintName']
				: null,
		);
	}
}
