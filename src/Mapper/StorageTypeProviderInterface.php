<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use ON\Data\Definition\Field\FieldInterface;

/**
 * Optional contract for FieldTypeInterface implementations that declare a canonical
 * dialect-agnostic database storage type for schema or migration generation.
 */
interface StorageTypeProviderInterface
{
	public static function getStorageType(FieldInterface $field): StorageType;
}
