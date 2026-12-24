<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function implode;
use ON\Data\Definition\Collection\CollectionInterface;

/** Mapeia nome de campo lógico da CollectionInterface para nome de coluna física. */
function collectionFieldColumn(CollectionInterface $collection, string $fieldName): string
{
	return $collection->hasField($fieldName)
		? $collection->getFields()->get($fieldName)->getColumn()
		: $fieldName;
}

/** @return list<string> Colunas físicas da PK (vazio se a coleção não definir PK). */
function collectionPrimaryKey(CollectionInterface $collection): array
{
	return $collection->hasPrimaryKey() ? $collection->getPrimaryKeyColumns() : [];
}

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
