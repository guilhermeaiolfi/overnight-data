<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\ForeignKeySchema;

final readonly class AddForeignKey implements SchemaOperationInterface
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
		return sprintf(
			'Add foreign key "%s" on "%s" (%s -> %s)',
			$this->foreignKey->name,
			$this->table,
			implode(', ', $this->foreignKey->columns),
			$this->foreignKey->referencedTable,
		);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new DropForeignKey($this->table, $this->foreignKey);
	}
}
