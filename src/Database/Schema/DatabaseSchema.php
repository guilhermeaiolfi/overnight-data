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
}
