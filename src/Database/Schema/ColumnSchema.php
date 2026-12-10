<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Field\SqlDefault;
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

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		$data = [
			'name' => $this->name,
			'storageType' => $this->storageType?->toArray(),
			'rawType' => $this->rawType,
			'nullable' => $this->nullable,
			'hasDefault' => $this->hasDefault,
			'autoIncrement' => $this->autoIncrement,
		];

		if ($this->hasDefault) {
			$data['default'] = $this->default instanceof SqlDefault
				? $this->default->toArray()
				: $this->default;
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		$storageType = is_array($data['storageType'] ?? null)
			? StorageType::fromArray($data['storageType'])
			: null;
		$hasDefault = (bool) ($data['hasDefault'] ?? false);
		$default = null;
		if ($hasDefault) {
			$rawDefault = $data['default'] ?? null;
			if (is_array($rawDefault)) {
				$default = SqlDefault::fromArray($rawDefault) ?? $rawDefault;
			} else {
				$default = $rawDefault;
			}
		}

		return new self(
			name: (string) ($data['name'] ?? ''),
			storageType: $storageType,
			rawType: is_string($data['rawType'] ?? null) ? $data['rawType'] : null,
			nullable: (bool) ($data['nullable'] ?? false),
			hasDefault: $hasDefault,
			default: $default,
			autoIncrement: (bool) ($data['autoIncrement'] ?? false),
		);
	}
}
