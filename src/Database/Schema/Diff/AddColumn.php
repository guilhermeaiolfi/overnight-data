<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\ColumnSchema;

final readonly class AddColumn implements SchemaOperationInterface
{
	public function __construct(
		public string $table,
		public ColumnSchema $column,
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
		return sprintf('Add column "%s.%s"', $this->table, $this->column->name);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new DropColumn($this->table, $this->column);
	}
}
