<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function implode;
use function is_int;
use function is_string;
use function strlen;

/** Extraction and strict deterministic encoding for canonical int|string key tuples. */
final class KeyTuple
{
	private function __construct()
	{
	}

	/**
	 * @param list<string> $fields
	 * @param array<string, mixed> $values
	 * @return list<int|string>|null
	 */
	public static function extract(array $fields, array $values): ?array
	{
		$tuple = [];
		foreach ($fields as $field) {
			$value = $values[$field] ?? null;
			if (! is_int($value) && ! is_string($value)) {
				return null;
			}
			$tuple[] = $value;
		}

		return $tuple;
	}

	/** @param list<string> $fields */
	public static function encodeSpec(array $fields): string
	{
		return implode("\0", $fields);
	}

	public static function encodeValue(int|string $value): string
	{
		return is_int($value) ? 'i:' . $value : 's:' . strlen($value) . ':' . $value;
	}

	/** @param list<int|string> $values */
	public static function encode(array $values): string
	{
		$parts = [];
		foreach ($values as $value) {
			$parts[] = self::encodeValue($value);
		}

		return implode('|', $parts);
	}
}
