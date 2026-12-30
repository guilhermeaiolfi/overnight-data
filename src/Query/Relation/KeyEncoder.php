<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;

/** Strict logical key matching after driver value conversion. */
final class KeyEncoder
{
	private function __construct()
	{
	}

	public static function encodeValue(mixed $value): string
	{
		return match (true) {
			is_int($value), is_string($value) => KeyTuple::encodeValue($value),
			is_float($value) => 'f:' . serialize($value),
			is_bool($value) => 'b:' . ($value ? '1' : '0'),
			default => throw LoadRuntimeException::nonScalarKeyValue('(value)', $value),
		};
	}

	/**
	 * @param list<scalar> $values
	 */
	public static function encodeTuple(array $values): string
	{
		$key = '';

		foreach ($values as $value) {
			$encoded = self::encodeValue($value);
			$key .= strlen($encoded) . ':' . $encoded . ';';
		}

		return $key;
	}

	/**
	 * Extract ordered scalar values for $fields from $source. Returns null if any
	 * configured key field is null.
	 *
	 * @param list<string> $fields
	 * @param Record|array<string, mixed> $source
	 * @return list<scalar>|null
	 */
	public static function extractTuple(array $fields, Record|array $source): ?array
	{
		$values = [];
		$hasNull = false;

		foreach ($fields as $field) {
			if ($source instanceof Record) {
				if (! $source->has($field)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				$value = $source->get($field);
			} else {
				if (! array_key_exists($field, $source)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				$value = $source[$field];
			}

			if ($value === null) {
				$hasNull = true;

				continue;
			}

			if (! is_scalar($value)) {
				throw LoadRuntimeException::nonScalarKeyValue($field, $value);
			}

			$values[] = $value;
		}

		return $hasNull ? null : $values;
	}
}
