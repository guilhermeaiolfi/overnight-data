<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\TableSchema;

final readonly class CreateTable implements SchemaOperationInterface
{
	public function __construct(
		public TableSchema $table,
	) {
	}

	public function isDestructive(): bool
	{
		return false;
	}

	public function tableName(): string
	{
		return $this->table->name;
	}

	public function describe(): string
	{
		return sprintf('Create table "%s"', $this->table->name);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new DropTable($this->table);
	}
}
