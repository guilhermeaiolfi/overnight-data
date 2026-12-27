<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use InvalidArgumentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;
use Stringable;

final class PassthroughFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['text'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		return StorageType::text();
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if ($value === null || is_scalar($value)) {
			return $value;
		}
		if ($value instanceof Stringable) {
			return (string) $value;
		}

		throw new InvalidArgumentException("Field '{$field->getName()}' expects scalar or stringable text.");
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return $value;
	}
}
