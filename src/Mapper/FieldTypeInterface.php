<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;

/**
 * Converts a logical field between its storage/input representations and its canonical PHP value.
 *
 * Canonical value semantics contract:
 * Canonical PHP values returned by {@see self::toPhp()} are stored by reference inside
 * immutable Record state snapshots, shared across projections, compared across shared-column
 * aliases and restored by reference on atomic RecordStore rollback.
 *
 * Because PHP `readonly` properties are shallow, implementations MUST return values with
 * deep value semantics: scalars, `null`, enums, deeply immutable value objects (such as
 * `DateTimeImmutable`), or arrays composed exclusively of value-semantic elements.
 * Implementations MUST normalize or detach mutable inputs (never returning caller-owned
 * mutable objects such as `DateTime` or graphs containing mutable objects), because in-place
 * mutation of a returned value would corrupt retained rollback snapshots and leak across
 * projections sharing the same canonical Record.
 */
interface FieldTypeInterface
{
	/**
	 * @return non-empty-list<non-empty-string>
	 */
	public static function getNames(): array;

	/**
	 * Convert a storage or input value to its canonical, deeply immutable PHP representation.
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
