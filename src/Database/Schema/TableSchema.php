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
}
