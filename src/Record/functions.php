<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function implode;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;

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

/** @internal Keep logical names of a shared field consistent, including explicit nulls. */
function expandFieldAliases(CollectionInterface $collection, array $values): array
{
	$aliases = $collection->getFieldAliases();
	if ($aliases === []) {
		return $values;
	}
	foreach ($values as $name => $value) {
		foreach ($aliases[$name] ?? [] as $alias) {
			if (array_key_exists($alias, $values) && $values[$alias] !== $value
				&& ! (is_object($value) && is_object($values[$alias]) && $values[$alias] == $value)) {
				throw new InvalidArgumentException("Conflicting aliases '{$name}' and '{$alias}' on '{$collection->getName()}'.");
			}
			$values[$alias] = $value;
		}
	}

	return $values;
}
