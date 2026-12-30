<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;

/**
 * Convert field values at the PHP boundary. A managed field encodes to a database
 * scalar or null. Decode a fresh object per occurrence if the result is mutable.
 * Managed DTOs detect replacements, so callers must reassign edited values.
 */
interface FieldTypeInterface
{
	/**
	 * @return non-empty-list<non-empty-string>
	 */
	public static function getNames(): array;

	/**
	 * Convert a storage or input value to its PHP representation.
	 */
	public static function toPhp(
		mixed $value,
		LeafNodeResolutionInterface $field,
	): mixed;

	public static function fromPhp(
		mixed $value,
		LeafNodeResolutionInterface $field,
	): mixed;
}
