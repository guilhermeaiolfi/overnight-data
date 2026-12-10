<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\ForeignKeySchema;

final readonly class DropForeignKey implements SchemaOperationInterface
{
	public function __construct(
		public string $table,
		public ForeignKeySchema $foreignKey,
	) {
	}

	public function isDestructive(): bool
	{
		return false;
	}

	public function tableName(): string
	{
		return $this->table;
	}

	public function describe(): string
	{
		return sprintf('Drop foreign key "%s" on "%s"', $this->foreignKey->name, $this->table);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new AddForeignKey($this->table, $this->foreignKey);
	}
}
