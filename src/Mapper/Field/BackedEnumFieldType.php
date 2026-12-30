<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;
use ReflectionEnum;
use ReflectionNamedType;

final class BackedEnumFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['backed-enum'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		$type = $field->getType();
		if (enum_exists($type) && is_a($type, BackedEnum::class, true)) {
			$backingType = (new ReflectionEnum($type))->getBackingType();
			if ($backingType instanceof ReflectionNamedType && $backingType->getName() === 'int') {
				return StorageType::int();
			}
		}

		$length = $field->getMaxLength();

		return StorageType::string($length > 0 ? $length : null);
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if ($value instanceof BackedEnum) {
			return $value;
		}

		$enum = self::resolveEnumClass($field);
		if (is_string($value) && (new ReflectionEnum($enum))->getBackingType()?->getName() === 'int') {
			$value = IntFieldType::toPhp($value, $field);
		}

		return $enum::from($value);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if (! $value instanceof BackedEnum) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' expects a backed enum instance.", $field->getName()),
			);
		}

		return $value->value;
	}

	/**
	 * @return class-string<BackedEnum>
	 */
	private static function resolveEnumClass(LeafNodeResolutionInterface $field): string
	{
		$type = $field->getType();
		if (! enum_exists($type) || ! is_a($type, BackedEnum::class, true)) {
			throw new InvalidArgumentException(
				sprintf("Field '%s' must declare a backed enum class; received '%s'.", $field->getName(), $type),
			);
		}

		/** @var class-string<BackedEnum> $type */
		return $type;
	}
}
