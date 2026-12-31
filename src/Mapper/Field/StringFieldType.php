<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use InvalidArgumentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;

final class StringFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['string'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		$length = $field->getMaxLength();

		return StorageType::string($length > 0 ? $length : null);
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return self::convertToString($value, $field);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		return self::convertToString($value, $field);
	}

	private static function convertToString(mixed $value, LeafNodeResolutionInterface $field): string
	{
		if (is_string($value)) {
			return $value;
		}

		if (is_int($value) || is_float($value) || is_bool($value)) {
			return (string) $value;
		}

		throw new InvalidArgumentException(
			sprintf("Field '%s' expects a string-compatible value.", $field->getName())
		);
	}
}
