<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use InvalidArgumentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;

final class BoolFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['bool', 'boolean'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		return StorageType::bool();
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return self::convertToBool($value, $field);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return self::convertToBool($value, $field);
	}

	private static function convertToBool(mixed $value, LeafNodeResolutionInterface $field): bool
	{
		if (is_bool($value)) {
			return $value;
		}

		if (is_int($value)) {
			return match ($value) {
				0 => false,
				1 => true,
				default => throw new InvalidArgumentException(
					sprintf("Field '%s' cannot convert integer '%d' to bool.", $field->getName(), $value)
				),
			};
		}

		if (is_float($value)) {
			return match ($value) {
				0.0 => false,
				1.0 => true,
				default => throw new InvalidArgumentException(
					sprintf("Field '%s' cannot convert float '%s' to bool.", $field->getName(), (string) $value)
				),
			};
		}

		if (! is_string($value)) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' expects a boolean-compatible value.", $field->getName())
			);
		}

		return match (strtolower(trim($value))) {
			'1', 'true', 'yes', 'on' => true,
			'0', 'false', 'no', 'off' => false,
			default => throw new InvalidArgumentException(
				sprintf("Field '%s' cannot convert ambiguous boolean value '%s'.", $field->getName(), $value)
			),
		};
	}
}
