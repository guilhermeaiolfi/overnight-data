<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use function ON\Data\Query\x;

/**
 * Wrap a loader's execution query once. Each batch replaces only the owner
 * predicate on the inner query, keeping all projections and joins in place.
 * @internal
 */
final class PartitionedRelationQuery
{
	private const RANK_ALIAS = '__ondata_rank';
	private const MEMBERSHIP_RANK_ALIAS = '__ondata_membership_rank';

	/** @var array<string, FieldInterface|null> Original output columns and conversion metadata. */
	private array $columns = [];
	/** @var list<ValueExpressionInterface> */
	private array $partition = [];
	/** @var list<string> */
	private array $ownerAliases = [];

	/** @param list<string> $ownerFields */
	public function __construct(
		private readonly SelectQuery|Join $source,
		private readonly array $ownerFields,
		private readonly string $alias,
	) {
		$query = $source->getQuery();
		$query->getSelections()->clearDefault();
		foreach ($query->getSelections()->getAll() as $selection) {
			$expression = $selection->getExpression();
			if ($expression instanceof AliasedExpression) {
				$expression = $expression->getExpression();
			}
			$this->columns[$selection->getSelectionKey()] = $expression instanceof FieldRef || $expression instanceof SourceFieldExpression
				? $expression->getField()
				: null;
		}
		foreach ($ownerFields as $name) {
			$field = $source->field($name);
			$this->partition[] = $field;
			$this->ownerAliases[] = $this->project($field, '__ondata_part_' . $name);
		}
	}

	/** @param list<Sort> $orderBy */
	public function first(array $orderBy): SelectQuery
	{
		$inner = $this->source->getQuery();
		$inner->getSelections()->add(
			x()->fn()->rowNumber()->over($this->partition, $orderBy)->as(self::RANK_ALIAS),
		);
		$ranked = $inner->as($this->alias);

		return $this->outerQuery($ranked)->where($ranked->field(self::RANK_ALIAS)->eq(1));
	}

	/** @param list<Sort> $orderBy Includes the destination's primary key. */
	public function page(array $orderBy, int $offset, ?int $limit): SelectQuery
	{
		$inner = $this->source->getQuery();
		$partition = $this->partition;
		$itemFields = [];
		if ($this->source instanceof Join && $this->source->getCollection()->hasPrimaryKey()) {
			foreach (array_diff($this->source->getCollection()->getPrimaryKey(), $this->ownerFields) as $key) {
				$field = $this->source->field($key);
				$itemFields[] = $field;
				$orderBy[] = $field->asc();
			}
		}

		if ($this->ordersByItemFields($orderBy)) {
			// All copies of an item tie. The collector folds them into one item.
			$rank = x()->fn()->denseRank();
		} else {
			// Joined sort values can differ. Select each item's first row before ranking.
			[$inner, $partition, $orderBy] = $this->distinctMemberships($itemFields, $orderBy);
			$rank = x()->fn()->rowNumber();
		}

		$inner->getSelections()->add($rank->over($partition, $orderBy)->as(self::RANK_ALIAS));
		$ranked = $inner->as($this->alias);
		$outer = $this->outerQuery($ranked);
		$position = $ranked->field(self::RANK_ALIAS);
		if ($offset > 0) {
			$outer->where($position->gt($offset));
		}
		if ($limit !== null) {
			$outer->where($position->lte($offset + $limit));
		}
		foreach ($this->ownerAliases as $alias) {
			$outer->orderBy($ranked->field($alias)->asc());
		}

		return $outer->orderBy($position->asc());
	}

	/** @param list<Sort> $sorts */
	private function ordersByItemFields(array $sorts): bool
	{
		foreach ($sorts as $sort) {
			$field = $sort->getExpression();
			if (! $field instanceof FieldRef || ($field->getSource() !== $this->source->getQuery() && $field->getSource() !== $this->source)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param list<FieldRef> $itemFields
	 * @param list<Sort> $orderBy
	 * @return array{SelectQuery, list<ValueExpressionInterface>, list<Sort>}
	 */
	private function distinctMemberships(array $itemFields, array $orderBy): array
	{
		$inner = $this->source->getQuery();
		$identity = [...$this->partition, ...$itemFields];
		foreach ($inner->getCollection()->getPrimaryKey() as $field) {
			$identity[] = $inner->field($field);
		}
		$inner->getSelections()->add(
			x()->fn()->rowNumber()->over($identity, $orderBy)->as(self::MEMBERSHIP_RANK_ALIAS),
		);

		$aliases = [];
		foreach ($orderBy as $index => $sort) {
			$aliases[] = $this->project($sort->getExpression(), '__ondata_sort_' . $index);
		}
		$memberships = $inner->as('__ondata_memberships');
		$distinct = $inner->related($memberships)->where($memberships->field(self::MEMBERSHIP_RANK_ALIAS)->eq(1));
		$partition = array_map($memberships->field(...), $this->ownerAliases);
		$sorts = [];
		foreach ($orderBy as $index => $sort) {
			$sorts[] = new Sort($memberships->field($aliases[$index]), $sort->getDirection());
		}

		return [$distinct, $partition, $sorts];
	}

	private function project(ValueExpressionInterface $expression, string $alias): string
	{
		$selections = $this->source->getQuery()->getSelections();
		if ($expression instanceof FieldRef) {
			foreach ($selections->getAll() as $selection) {
				$field = $selection->getFieldRef();
				if ($field !== null && $field->getSource() === $expression->getSource() && $field->getName() === $expression->getName()) {
					return $selection->getSelectionKey();
				}
			}
		}
		$selections->add($expression->as($alias));

		return $alias;
	}

	private function outerQuery(DerivedSelectQuery $ranked): SelectQuery
	{
		$outer = $ranked->getInnerQuery()->related($ranked);
		$outer->getSelections()->clear();
		foreach ($this->columns as $alias => $field) {
			$outer->getSelections()->add((new SourceFieldExpression($ranked, $alias, $field))->as($alias));
		}

		return $outer;
	}
}
