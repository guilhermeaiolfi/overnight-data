<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function in_array;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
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

/** Command payloads already use physical columns. Hooks can also supply unambiguous field names. */
function commandColumn(CollectionInterface $collection, string $input): string
{
	return $collection->getFieldNameByColumn($input) !== $input ? $input : collectionFieldColumn($collection, $input);
}

/** @param array<string, mixed> $workingColumns */
function readWorkingValue(ValueRef $reference, array $workingColumns, bool &$found): mixed
{
	$field = $reference->fieldName();
	$column = collectionFieldColumn($reference->record->collection, $field);
	if (array_key_exists($column, $workingColumns)) {
		$found = true;

		return $workingColumns[$column];
	}
	$found = $reference->record->has($field);

	return $found ? $reference->record->get($field) : null;
}

/** @return array<string, mixed> Confirmed values for physical commands. */
function recordColumns(Record $record): array
{
	$columns = [];
	foreach ($record->fields() as $field => $value) {
		$columns[collectionFieldColumn($record->collection, $field)] = $value;
	}

	return $columns;
}

/** Convert the query observation protocol to logical store inputs. */
function recordObservations(array $observations): array
{
	foreach ($observations as $i => $observation) {
		$collection = $observation['collection'];
		$observations[$i]['rows'] = array_map($collection->mapRowFromColumns(...), $observation['rows']);
		foreach ($observation['slices'] as $j => $slice) {
			$slice['fields'] = array_map($collection->getFieldNameByColumn(...), $slice['columns']);
			unset($slice['columns']);
			$observations[$i]['slices'][$j] = $slice;
		}
	}

	return $observations;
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
