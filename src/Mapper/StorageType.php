<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use InvalidArgumentException;

final readonly class StorageType
{
	public function __construct(
		public StorageTypeKind $kind,
		public ?int $length = null,
		public ?int $precision = null,
		public ?int $scale = null,
		public bool $unsigned = false,
	) {
		if ($length !== null && $length < 1) {
			throw new InvalidArgumentException('Storage type length must be at least 1.');
		}

		if ($precision !== null && $precision < 0) {
			throw new InvalidArgumentException('Storage type precision must be non-negative.');
		}

		if ($scale !== null && $scale < 0) {
			throw new InvalidArgumentException('Storage type scale must be non-negative.');
		}

		if ($scale !== null && $precision === null) {
			throw new InvalidArgumentException('Storage type scale requires a precision.');
		}

		if ($precision !== null && $scale !== null && $scale > $precision) {
			throw new InvalidArgumentException('Storage type scale cannot exceed precision.');
		}

		if ($kind === StorageTypeKind::DECIMAL && $precision === 0) {
			throw new InvalidArgumentException('Decimal precision must be at least 1.');
		}
	}

	public static function int(bool $unsigned = false): self
	{
		return new self(StorageTypeKind::INT, unsigned: $unsigned);
	}

	public static function bigint(bool $unsigned = false): self
	{
		return new self(StorageTypeKind::BIGINT, unsigned: $unsigned);
	}

	public static function float(bool $unsigned = false): self
	{
		return new self(StorageTypeKind::FLOAT, unsigned: $unsigned);
	}

	public static function decimal(?int $precision = null, ?int $scale = null, bool $unsigned = false): self
	{
		return new self(StorageTypeKind::DECIMAL, precision: $precision, scale: $scale, unsigned: $unsigned);
	}

	public static function bool(): self
	{
		return new self(StorageTypeKind::BOOL);
	}

	public static function string(?int $length = null): self
	{
		return new self(StorageTypeKind::STRING, length: $length);
	}

	public static function text(): self
	{
		return new self(StorageTypeKind::TEXT);
	}

	public static function binary(?int $length = null): self
	{
		return new self(StorageTypeKind::BINARY, length: $length);
	}

	public static function date(): self
	{
		return new self(StorageTypeKind::DATE);
	}

	public static function datetime(?int $precision = null): self
	{
		return new self(StorageTypeKind::DATETIME, precision: $precision);
	}

	public static function time(?int $precision = null): self
	{
		return new self(StorageTypeKind::TIME, precision: $precision);
	}

	public static function json(): self
	{
		return new self(StorageTypeKind::JSON);
	}

	public static function uuid(): self
	{
		return new self(StorageTypeKind::UUID);
	}

	public function withLength(?int $length): self
	{
		return new self($this->kind, $length, $this->precision, $this->scale, $this->unsigned);
	}

	public function withPrecision(?int $precision): self
	{
		return new self($this->kind, $this->length, $precision, $this->scale, $this->unsigned);
	}

	public function withScale(?int $scale): self
	{
		return new self($this->kind, $this->length, $this->precision, $scale, $this->unsigned);
	}

	public function withUnsigned(bool $unsigned = true): self
	{
		return new self($this->kind, $this->length, $this->precision, $this->scale, $unsigned);
	}

	public function equals(self $other): bool
	{
		return $this->kind === $other->kind
			&& $this->length === $other->length
			&& $this->precision === $other->precision
			&& $this->scale === $other->scale
			&& $this->unsigned === $other->unsigned;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		$data = ['kind' => $this->kind->value];
		if ($this->length !== null) {
			$data['length'] = $this->length;
		}
		if ($this->precision !== null) {
			$data['precision'] = $this->precision;
		}
		if ($this->scale !== null) {
			$data['scale'] = $this->scale;
		}
		if ($this->unsigned) {
			$data['unsigned'] = true;
		}

		return $data;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function fromArray(array $data): self
	{
		return new self(
			kind: StorageTypeKind::from((string) ($data['kind'] ?? '')),
			length: isset($data['length']) ? (int) $data['length'] : null,
			precision: isset($data['precision']) ? (int) $data['precision'] : null,
			scale: isset($data['scale']) ? (int) $data['scale'] : null,
			unsigned: (bool) ($data['unsigned'] ?? false),
		);
	}
}
