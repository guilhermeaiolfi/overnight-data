<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Relation\ForeignKeyAction;

final readonly class ForeignKeySchema
{
	/**
	 * @param non-empty-list<string> $columns
	 * @param non-empty-list<string> $referencedColumns
	 */
	public function __construct(
		public string $name,
		public array $columns,
		public string $referencedTable,
		public array $referencedColumns,
		public ForeignKeyAction $onDelete = ForeignKeyAction::NO_ACTION,
		public ForeignKeyAction $onUpdate = ForeignKeyAction::NO_ACTION,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Foreign key name cannot be empty.');
		}

		if ($columns === [] || $referencedColumns === [] || count($columns) !== count($referencedColumns)) {
			throw new InvalidArgumentException(sprintf('Foreign key "%s" columns and referenced columns must be non-empty and match in length.', $name));
		}
	}

	public function sameStructureAs(self $other): bool
	{
		return $this->columns === $other->columns
			&& $this->referencedTable === $other->referencedTable
			&& $this->referencedColumns === $other->referencedColumns
			&& $this->onDelete === $other->onDelete
			&& $this->onUpdate === $other->onUpdate;
	}

	public function signature(): string
	{
		return sprintf(
			'%s->%s(%s)|%s|%s',
			implode(',', $this->columns),
			$this->referencedTable,
			implode(',', $this->referencedColumns),
			$this->onDelete->value,
			$this->onUpdate->value,
		);
	}
}
