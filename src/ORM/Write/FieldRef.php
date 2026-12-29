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
 * Minimal ORM logical field reference extending ON\Database ColumnExpr:
 * inherits native operators (eq, neq, gt, in, isNull, asc, desc, as) without a global WeakMap,
 * carrying the owning collection and logical field name for ORM-side projection/validation.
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
