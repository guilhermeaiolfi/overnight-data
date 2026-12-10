<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\ColumnSchema;

final readonly class AlterColumn implements SchemaOperationInterface
{
	public function __construct(
		public string $table,
		public ColumnSchema $from,
		public ColumnSchema $to,
		public bool $destructive = false,
	) {
	}

	public function isDestructive(): bool
	{
		return $this->destructive;
	}

	public function tableName(): string
	{
		return $this->table;
	}

	public function describe(): string
	{
		return sprintf('Alter column "%s.%s"', $this->table, $this->to->name);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new self($this->table, $this->to, $this->from, false);
	}
}
