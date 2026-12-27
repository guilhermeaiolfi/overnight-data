<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Field;

use JsonException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\FieldTypeInterface;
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
		if (is_string($value)) {
			return self::decodeJson($value);
		}
		if ($value === null || is_scalar($value)) {
			return $value;
		}

		// Drivers may return decoded data. Normalize nested objects and PHP references
		// to the same detached arrays as a JSON document, preserving integral floats.
		return self::decodeJson(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if ($value === null || is_string($value)) {
			return $value;
		}

		return self::encodeJson($value);
	}

	private static function decodeJson(string $value): mixed
	{
		try {
			return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException $exception) {
			throw $exception;
		}
	}

	private static function encodeJson(mixed $value): string
	{
		try {
			return json_encode($value, JSON_THROW_ON_ERROR);
		} catch (JsonException $exception) {
			throw $exception;
		}
	}
}
