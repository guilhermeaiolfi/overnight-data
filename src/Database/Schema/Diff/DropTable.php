<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\TableSchema;

final readonly class DropTable implements SchemaOperationInterface
{
	public function __construct(
		public TableSchema $table,
	) {
	}

	public function isDestructive(): bool
	{
		return true;
	}

	public function tableName(): string
	{
		return $this->table->name;
	}

	public function describe(): string
	{
		return sprintf('Drop table "%s"', $this->table->name);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new CreateTable($this->table);
	}
}
