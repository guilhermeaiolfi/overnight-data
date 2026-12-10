<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use InvalidArgumentException;
use ON\Data\Mapper\StorageType;

final readonly class ColumnSchema
{
	public function __construct(
		public string $name,
		public ?StorageType $storageType,
		public ?string $rawType = null,
		public bool $nullable = false,
		public bool $hasDefault = false,
		public mixed $default = null,
		public bool $autoIncrement = false,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Column name cannot be empty.');
		}

		if ($storageType === null && ($rawType === null || trim($rawType) === '')) {
			throw new InvalidArgumentException(sprintf('Column "%s" requires either a StorageType or a non-empty rawType.', $name));
		}
	}
}
