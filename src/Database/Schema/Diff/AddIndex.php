<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\IndexSchema;

final readonly class AddIndex implements SchemaOperationInterface
{
	public function __construct(
		public string $table,
		public IndexSchema $index,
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
		return sprintf('Add %sindex "%s" on "%s" (%s)', $this->index->unique ? 'unique ' : '', $this->index->name, $this->table, implode(', ', $this->index->columns));
	}

	public function inverse(): SchemaOperationInterface
	{
		return new DropIndex($this->table, $this->index);
	}
}
