<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use InvalidArgumentException;

final readonly class IndexSchema
{
	/**
	 * @param non-empty-list<string> $columns
	 */
	public function __construct(
		public string $name,
		public array $columns,
		public bool $unique = false,
		public bool $autoNamed = false,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Index name cannot be empty.');
		}

		if ($columns === []) {
			throw new InvalidArgumentException(sprintf('Index "%s" requires at least one column.', $name));
		}
	}

	/**
	 * @return array{name: string, columns: non-empty-list<string>, unique: bool, autoNamed: bool}
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'columns' => $this->columns,
			'unique' => $this->unique,
			'autoNamed' => $this->autoNamed,
		];
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$columns = array_values(array_map(static fn (mixed $col): string => (string) $col, (array) ($data['columns'] ?? [])));
		if ($columns === []) {
			throw new InvalidArgumentException(sprintf('Index "%s" requires at least one column.', (string) ($data['name'] ?? '')));
		}

		return new self(
			name: (string) ($data['name'] ?? ''),
			columns: $columns,
			unique: (bool) ($data['unique'] ?? false),
			autoNamed: (bool) ($data['autoNamed'] ?? false),
		);
	}
}
