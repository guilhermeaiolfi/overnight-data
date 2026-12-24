<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function array_values;
use function implode;
use function in_array;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Write\FieldRef;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use function sprintf;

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

/**
 * @return list<list<string>> Todas as chaves únicas em colunas físicas (PK primeiro + índices unique).
 */
function collectionUniqueKeys(CollectionInterface $collection): array
{
	$specs = [];
	if ($collection->hasPrimaryKey()) {
		$specs[] = $collection->getPrimaryKeyColumns();
	}
	foreach ($collection->getIndexes() as $idx) {
		if (! $idx['unique']) {
			continue;
		}
		$cols = [];
		foreach ($idx['fields'] as $fieldName) {
			$cols[] = collectionFieldColumn($collection, $fieldName);
		}
		$specs[] = $cols;
	}

	$seen = [];
	$out = [];
	foreach ($specs as $spec) {
		$k = specKey($spec);
		if (! isset($seen[$k])) {
			$seen[$k] = true;
			$out[] = array_values($spec);
		}
	}

	return $out;
}

/**
 * Cria FieldRef (subclasse de ON\Database\Query\Expression\ColumnExpr) mapeando
 * campo lógico -> coluna física e preservando coleção de origem + nome lógico.
 */
function collectionFieldRef(
	CollectionInterface $collection,
	string $fieldOrColumn,
	?string $qualifier = null,
): FieldRef {
	$physicalCol = collectionFieldColumn($collection, $fieldOrColumn);

	return new FieldRef(
		$collection->getName(),
		$fieldOrColumn,
		$physicalCol,
		$qualifier ?? $collection->getTable(),
	);
}

/**
 * Valida que um ValueExpressionInterface (FieldRef ou ColumnExpr) pertence à coleção alvo
 * (inclusive distinguindo coleções diferentes sobre a mesma tabela física).
 */
function assertExpressionBelongsToCollection(
	ValueExpressionInterface $expr,
	CollectionInterface $collection,
	?string $qualifiedTable = null,
): void {
	collectionExpressionCheck($collection, $qualifiedTable)->expression($expr);
}

/** Nested SELECTs own their column namespace. */
function collectionExpressionCheck(CollectionInterface $collection, ?string $qualifiedTable): ExprRewriter
{
	return new ExprRewriter(static function (ValueExpressionInterface $expr) use ($collection, $qualifiedTable): ValueExpressionInterface {
		assertCollectionLeaf($expr, $collection, $qualifiedTable);

		return $expr;
	});
}

function assertCollectionLeaf(ValueExpressionInterface $expr, CollectionInterface $collection, ?string $qualifiedTable): void
{
	if ($expr instanceof FieldRef) {
		if ($expr->collectionName !== $collection->getName()) {
			throw new InvalidArgumentException(sprintf(
				"Expression for collection '%s' does not match target '%s'.",
				$expr->collectionName,
				$collection->getName(),
			));
		}

		return;
	}

	if ($expr instanceof ColumnExpr && $expr->qualifier !== null) {
		$allowed = [$collection->getTable()];
		if ($qualifiedTable !== null && $qualifiedTable !== '') {
			$allowed[] = $qualifiedTable;
		}
		if (! in_array($expr->qualifier, $allowed, true)) {
			throw new InvalidArgumentException(sprintf(
				"Expression qualifier '%s' does not match target collection '%s' (table '%s').",
				$expr->qualifier,
				$collection->getName(),
				$collection->getTable(),
			));
		}
	}
}

/**
 * Valida que todos os FieldRef/ColumnExpr dentro de uma condição pertencem à coleção alvo.
 */
function assertConditionBelongsToCollection(
	ConditionInterface $condition,
	CollectionInterface $collection,
	?string $qualifiedTable = null,
): void {
	collectionExpressionCheck($collection, $qualifiedTable)->condition($condition);
}

/** @param list<string> $columns */
function specKey(array $columns): string
{
	return implode("\0", $columns);
}
