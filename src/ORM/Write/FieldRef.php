<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use function in_array;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use function sprintf;

/**
 * Referência mínima de campo lógico do ORM que estende ColumnExpr de ON\Database:
 * herda todos os operadores nativos (eq, neq, gt, in, isNull, asc, desc, as) sem WeakMap global,
 * carregando a coleção de origem e o nome lógico para projeção/validação no lado ORM.
 */
final class FieldRef extends ColumnExpr
{
	public function __construct(
		public readonly string $collectionName,
		public readonly string $logicalName,
		string $columnName,
		?string $qualifier = null,
	) {
		parent::__construct($columnName, $qualifier);
	}

	public static function forCollection(
		CollectionInterface $collection,
		string $fieldName,
		?string $qualifier = null,
	): self {
		$physicalCol = $collection->getField($fieldName)?->getColumn()
			?? throw new InvalidArgumentException("Unknown field '{$collection->getName()}.{$fieldName}'.");

		return new self(
			$collection->getName(),
			$fieldName,
			$physicalCol,
			$qualifier ?? $collection->getTable(),
		);
	}

	public static function assertExpressionBelongsTo(
		ValueExpressionInterface $expr,
		CollectionInterface $collection,
		?string $qualifiedTable = null,
	): void {
		self::collectionCheck($collection, $qualifiedTable)->expression($expr);
	}

	public static function assertConditionBelongsTo(
		ConditionInterface $condition,
		CollectionInterface $collection,
		?string $qualifiedTable = null,
	): void {
		self::collectionCheck($collection, $qualifiedTable)->condition($condition);
	}

	public static function assertLeafBelongsTo(
		ValueExpressionInterface $expr,
		CollectionInterface $collection,
		?string $qualifiedTable,
	): void {
		if ($expr instanceof self) {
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

	/** Nested SELECTs own their column namespace. */
	private static function collectionCheck(CollectionInterface $collection, ?string $qualifiedTable): ExprRewriter
	{
		return new ExprRewriter(static function (ValueExpressionInterface $expr) use ($collection, $qualifiedTable): ValueExpressionInterface {
			self::assertLeafBelongsTo($expr, $collection, $qualifiedTable);

			return $expr;
		});
	}
}
