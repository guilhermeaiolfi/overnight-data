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
}
