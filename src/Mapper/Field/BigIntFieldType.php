<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use InvalidArgumentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;

final class BigIntFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['bigint', 'biginteger', 'bigprimary'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		return StorageType::bigint($field->isUnsigned());
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return self::convertToIntegerString($value, $field);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		return self::convertToIntegerString($value, $field);
	}

	private static function convertToIntegerString(mixed $value, LeafNodeResolutionInterface $field): string
	{
		if (is_int($value)) {
			$value = (string) $value;
		}

		if (! is_string($value)) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' expects an integer string or integer.", $field->getName()),
			);
		}

		$normalized = trim($value);
		if ($normalized === '' || preg_match('/^[+-]?\d+$/', $normalized) !== 1) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' expects a base-10 integer string; received '%s'.", $field->getName(), $value),
			);
		}

		if (str_starts_with($normalized, '+')) {
			$normalized = substr($normalized, 1);
		}

		$negative = str_starts_with($normalized, '-');
		if ($negative) {
			$normalized = substr($normalized, 1);
		}

		$normalized = ltrim($normalized, '0');
		$normalized = $normalized === '' ? '0' : $normalized;

		if ($normalized === '0') {
			return '0';
		}

		return $negative ? '-' . $normalized : $normalized;
	}
}
