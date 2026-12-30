<?php

declare(strict_types=1);

namespace ON\Data\Database;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Record\Record;

/** Driver values inherit storage codecs unless the application registers a database override. */
final class DatabaseRepresentation extends StorageRepresentation
{
	/** @internal Write canonical storage values without a redundant round trip through PHP. */
	public static function encode(ConversionGateway $gateway, LeafNodeResolution $field, mixed $value): mixed
	{
		Record::assertValue($field->getName(), $value);
		if ($value === null) {
			return null;
		}
		$manager = $gateway->getMapperManager();
		$type = $manager->resolveFieldType($field);
		if ($type === null || $manager->resolveFieldTypeCodec($type, self::class) === $manager->resolveFieldTypeCodec($type, parent::class)) {
			return $value;
		}

		return $gateway->to(parent::class, $value, self::class, $field);
	}
}
