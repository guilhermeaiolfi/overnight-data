<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function implode;

/**
 * @param list<string> $columns
 * @param array<string, mixed> $fields
 * @return list<int|string>|null
 */
function extractKeyTuple(array $columns, array $fields): ?array
{
	$tuple = [];
	foreach ($columns as $column) {
		$value = $fields[$column] ?? null;
		if (! is_int($value) && ! is_string($value)) {
			return null;
		}
		$tuple[] = $value;
	}

	return $tuple;
}

/** @param list<string> $columns */
function specKey(array $columns): string
{
	return implode("\0", $columns);
}
