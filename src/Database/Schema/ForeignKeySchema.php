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

	/**
	 * @return array{
	 *     name: string,
	 *     columns: non-empty-list<string>,
	 *     referencedTable: string,
	 *     referencedColumns: non-empty-list<string>,
	 *     onDelete: string,
	 *     onUpdate: string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'columns' => $this->columns,
			'referencedTable' => $this->referencedTable,
			'referencedColumns' => $this->referencedColumns,
			'onDelete' => $this->onDelete->value,
			'onUpdate' => $this->onUpdate->value,
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$columns = array_values(array_map(static fn (mixed $col): string => (string) $col, (array) ($data['columns'] ?? [])));
		$referencedColumns = array_values(array_map(static fn (mixed $col): string => (string) $col, (array) ($data['referencedColumns'] ?? [])));
		if ($columns === [] || $referencedColumns === []) {
			throw new InvalidArgumentException(sprintf('Foreign key "%s" requires non-empty columns and referencedColumns.', (string) ($data['name'] ?? '')));
		}

		return new self(
			name: (string) ($data['name'] ?? ''),
			columns: $columns,
			referencedTable: (string) ($data['referencedTable'] ?? ''),
			referencedColumns: $referencedColumns,
			onDelete: ForeignKeyAction::fromString((string) ($data['onDelete'] ?? 'NO ACTION')),
			onUpdate: ForeignKeyAction::fromString((string) ($data['onUpdate'] ?? 'NO ACTION')),
		);
	}
}
