<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function array_map;
use function is_array;
use ON\Data\Record\ValueRef;
use ON\Data\Support\ImmutableValue;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\RawCondition;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\RawExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use ON\Database\Query\SelectBuilder;
use function spl_object_id;

/** @internal Isolate literal, raw-parameter, and metadata values inside write conditions. */
final class ConditionValues
{
	private function __construct()
	{
	}

	public static function isolate(ConditionInterface $condition): ConditionInterface
	{
		if ($condition instanceof RawCondition) {
			return $condition->parameters === []
				? $condition
				: new RawCondition($condition->sql, self::isolateParams($condition->parameters));
		}
		if ($condition instanceof LogicalCondition) {
			$parts = array_map(self::isolate(...), $condition->conditions);

			return $parts === $condition->conditions
				? $condition
				: new LogicalCondition($condition->operator, $parts);
		}
		if ($condition instanceof NotCondition) {
			$inner = self::isolate($condition->condition);

			return $inner === $condition->condition
				? $condition
				: new NotCondition($inner);
		}

		return self::rewriter()->condition($condition);
	}

	/** @return array{0: ConditionList, 1: array<int, ConditionInterface>} */
	public static function freezeList(ConditionList $conditions): array
	{
		$frozen = new ConditionList();
		$remapped = [];
		foreach ($conditions->getItems() as $item) {
			$original = $item->getCondition();
			$isolated = self::isolate($original);
			$remapped[spl_object_id($original)] = $isolated;
			$frozen->add($isolated, $item->getTagSet(), ImmutableValue::isolateArray($item->getMeta()));
		}

		return [$frozen, $remapped];
	}

	private static function rewriter(): ExprRewriter
	{
		static $rewriter = null;
		if ($rewriter !== null) {
			return $rewriter;
		}

		$rewriter = new ExprRewriter(
			leaf: static function (ValueExpressionInterface $expr): ValueExpressionInterface {
				if ($expr instanceof LiteralExpr) {
					if ($expr->value instanceof ValueRef) {
						return $expr;
					}
					$value = ImmutableValue::isolate($expr->value);

					return is_array($expr->value) || $value !== $expr->value ? new LiteralExpr($value) : $expr;
				}
				if ($expr instanceof RawExpr && $expr->parameters !== []) {
					return new RawExpr($expr->sql, self::isolateParams($expr->parameters));
				}

				return $expr;
			},
			subquery: static function (SelectBuilder $query) use (&$rewriter): SelectBuilder {
				/** @var ExprRewriter $rewriter */
				return $query->copy($rewriter);
			},
		);

		return $rewriter;
	}

	/**
	 * @param list<mixed> $parameters
	 * @return list<mixed>
	 */
	private static function isolateParams(array $parameters): array
	{
		$isolated = [];
		foreach ($parameters as $value) {
			$isolated[] = $value instanceof ValueRef ? $value : ImmutableValue::isolate($value);
		}

		return $isolated;
	}
}
