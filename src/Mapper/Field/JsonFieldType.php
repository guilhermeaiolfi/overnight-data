<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\JsonDocument;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;

final class JsonFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['json'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		return StorageType::json();
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		return JsonDocument::decode(is_string($value) ? $value : JsonDocument::encode($value));
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		return JsonDocument::encode($value);
	}
}
