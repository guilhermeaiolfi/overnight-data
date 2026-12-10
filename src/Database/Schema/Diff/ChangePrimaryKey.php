<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

final readonly class ChangePrimaryKey implements SchemaOperationInterface
{
	/**
	 * @param list<string> $from
	 * @param list<string> $to
	 */
	public function __construct(
		public string $table,
		public array $from,
		public array $to,
		public ?string $constraintName = null,
	) {
	}

	public function isDestructive(): bool
	{
		return $this->from !== [];
	}

	public function tableName(): string
	{
		return $this->table;
	}

	public function describe(): string
	{
		return sprintf(
			'Change primary key on "%s" ([%s] -> [%s])',
			$this->table,
			implode(', ', $this->from),
			implode(', ', $this->to),
		);
	}

	public function inverse(): SchemaOperationInterface
	{
		return new self($this->table, $this->to, $this->from);
	}
}
