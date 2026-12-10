<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\IndexSchema;

final readonly class DropIndex implements SchemaOperationInterface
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
		return sprintf('Drop index "%s" on "%s"', $this->index->name, $this->table);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new AddIndex($this->table, $this->index);
	}
}
