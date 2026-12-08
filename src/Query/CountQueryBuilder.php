<?php

declare(strict_types=1);

namespace ON\Data\Query;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\CountRequiresRootIdentityException;
use ON\Data\Query\Expression\FieldRef;

/**
 * Normalizes a {@see SelectQuery} into a root count aggregate query and executes it.
 *
 * @internal
 */
final class CountQueryBuilder
{
	private const AGGREGATE_ALIAS = '__count';

	private const DERIVED_ALIAS = 'count_rows';

	private const ROW_LITERAL_ALIAS = '__count_row';

	public static function count(SelectQuery $query, QueryExecutorInterface $executor): int
	{
		$countQuery = $query->copyForCount();
		$executable = $countQuery;

		if ($countQuery->getGroups() !== [] || $countQuery->getHavingConditions() !== []) {
			// Count groups after HAVING: SELECT 1 ... GROUP BY/HAVING, then outer COUNT(*).
			$countQuery->getSelections()->addAll([x()->literal(1)->as(self::ROW_LITERAL_ALIAS)]);
			$executable = new SelectQuery($countQuery->as(self::DERIVED_ALIAS), $executor);
			$executable->select(x()->count($executable->all())->as(self::AGGREGATE_ALIAS));
		} else {
			$primaryKeyFields = self::rootPrimaryKeyFields($countQuery);

			if ($primaryKeyFields === []) {
				throw CountRequiresRootIdentityException::forQuery($query);
			}

			if (count($primaryKeyFields) === 1) {
				// Single PK: COUNT(DISTINCT pk) so joins do not inflate the total.
				$countQuery->getSelections()->addAll([
					$primaryKeyFields[0]->countDistinct()->as(self::AGGREGATE_ALIAS),
				]);
			} else {
				// Composite PK: GROUP BY every PK column, then outer COUNT(*).
				$countQuery->getSelections()->addAll([x()->literal(1)->as(self::ROW_LITERAL_ALIAS)]);
				$countQuery->groupBy(...$primaryKeyFields);
				$executable = new SelectQuery($countQuery->as(self::DERIVED_ALIAS), $executor);
				$executable->select(x()->count($executable->all())->as(self::AGGREGATE_ALIAS));
			}
		}

		$row = $executable->fetchOne();

		return is_array($row) ? (int) ($row[self::AGGREGATE_ALIAS] ?? 0) : 0;
	}

	/**
	 * @return list<FieldRef>
	 */
	private static function rootPrimaryKeyFields(SelectQuery $query): array
	{
		$from = $query->getFrom();

		if (! $from instanceof CollectionInterface || ! $from->hasPrimaryKey()) {
			return [];
		}

		$fields = [];

		foreach ($from->getPrimaryKey() as $fieldName) {
			$field = $query->field($fieldName);

			if (! $field instanceof FieldRef) {
				return [];
			}

			$fields[] = $field;
		}

		return $fields;
	}
}
