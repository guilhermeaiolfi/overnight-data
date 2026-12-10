<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Blueprint;

use Closure;
use InvalidArgumentException;
use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Mapper\StorageType;

final class ColumnBlueprint
{
	private bool $nullable = false;

	private bool $hasDefault = false;

	private mixed $default = null;

	private bool $autoIncrement = false;

	/**
	 * @param (?Closure(string, bool, ?string): void) $onIndex
	 */
	public function __construct(
		public readonly string $name,
		private ?StorageType $storageType,
		private readonly ?string $rawType = null,
		private readonly ?Closure $onIndex = null,
	) {
		if (trim($name) === '') {
			throw new InvalidArgumentException('Column name cannot be empty.');
		}
	}

	/**
	 * @param (?Closure(string, bool, ?string): void) $onIndex
	 */
	public static function fromType(string $name, StorageType|string $type, ?Closure $onIndex = null): self
	{
		if ($type instanceof StorageType) {
			return new self($name, $type, null, $onIndex);
		}

		$trimmed = trim($type);
		if ($trimmed === '') {
			throw new InvalidArgumentException(sprintf('Column "%s" requires a non-empty type.', $name));
		}

		return new self($name, null, $trimmed, $onIndex);
	}

	public function index(?string $name = null, bool $unique = false): self
	{
		if ($this->onIndex !== null) {
			($this->onIndex)($this->name, $unique, $name);
		}

		return $this;
	}

	public function unique(?string $name = null): self
	{
		return $this->index($name, true);
	}

	public function nullable(bool $nullable = true): self
	{
		$this->nullable = $nullable;

		return $this;
	}

	public function default(mixed $value): self
	{
		$this->hasDefault = true;
		$this->default = $value;

		return $this;
	}

	public function noDefault(): self
	{
		$this->hasDefault = false;
		$this->default = null;

		return $this;
	}

	public function autoIncrement(bool $autoIncrement = true): self
	{
		$this->autoIncrement = $autoIncrement;

		return $this;
	}

	public function unsigned(bool $unsigned = true): self
	{
		if ($this->storageType !== null) {
			$this->storageType = $this->storageType->withUnsigned($unsigned);
		}

		return $this;
	}

	public function toColumnSchema(): ColumnSchema
	{
		return new ColumnSchema(
			name: $this->name,
			storageType: $this->storageType,
			rawType: $this->rawType,
			nullable: $this->nullable,
			hasDefault: $this->hasDefault,
			default: $this->default,
			autoIncrement: $this->autoIncrement,
		);
	}
}
