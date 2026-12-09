<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;

final class StorageFileFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['file'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		return StorageType::int();
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return $value === null ? null : (int) $value;
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return $value === null ? null : (int) $value;
	}
}
