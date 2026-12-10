<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\ColumnSchema;

final readonly class DropColumn implements SchemaOperationInterface
{
	public function __construct(
		public string $table,
		public ColumnSchema $column,
	) {
	}

	public function isDestructive(): bool
	{
		return true;
	}

	public function tableName(): string
	{
		return $this->table;
	}

	public function describe(): string
	{
		return sprintf('Drop column "%s.%s"', $this->table, $this->column->name);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new AddColumn($this->table, $this->column);
	}
}
