<?php

declare(strict_types=1);

namespace ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Query\Condition\ComparisonCondition;
use ON\Data\Query\Condition\ComparisonOperator;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ExistsCondition;
use ON\Data\Query\Condition\InCondition;
use ON\Data\Query\Condition\LogicalCondition;
use ON\Data\Query\Condition\LogicalOperator;
use ON\Data\Query\Condition\NotCondition;
use ON\Data\Query\Condition\NullCondition;
use ON\Data\Query\Condition\NullOperator;
use ON\Data\Query\Expression\AggregateExpression;
use ON\Data\Query\Expression\AggregateFunction;
use ON\Data\Query\Expression\ExpressionOperandNormalizer;
use ON\Data\Query\Expression\LiteralExpression;
use ON\Data\Query\Expression\RawSqlExpression;
use ON\Data\Query\Expression\RecordLiteral;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Expression\ValueOperation;
use ON\Data\Query\Expression\ValueOperationExpression;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\Sort\SortDirection;

final class ExpressionFactory
{
	private ?ExpressionFunctionFactory $functions = null;

	public function fn(): ExpressionFunctionFactory
	{
		return $this->functions ??= new ExpressionFunctionFactory();
	}

	public function literal(mixed $value): LiteralExpression
	{
		return new LiteralExpression($value);
	}

	/**
	 * Build a raw SQL fragment for features the typed query model does not cover yet.
	 *
	 * The `$sql` string is trusted application SQL: identifiers and function names are
	 * interpolated verbatim into the backend statement. Never concatenate request or
	 * user-controlled input into `$sql`. Bind dynamic *values* through `$parameters`
	 * (`?` placeholders) only.
	 *
	 * @param list<mixed> $parameters
	 */
	public function rawSql(string $sql, array $parameters = []): RawSqlExpression
	{
		return new RawSqlExpression($sql, array_values($parameters));
	}

	public function eq(ValueExpressionInterface|SelectQuery $left, mixed $right): ConditionInterface
	{
		if ($right === null) {
			return new NullCondition($this->normalizeExpression($left), NullOperator::IS_NULL);
		}

		return new ComparisonCondition($this->normalizeExpression($left), ComparisonOperator::EQ, $this->normalizeOperand($right, 'comparison'));
	}

	public function neq(ValueExpressionInterface|SelectQuery $left, mixed $right): ConditionInterface
	{
		if ($right === null) {
			return new NullCondition($this->normalizeExpression($left), NullOperator::IS_NOT_NULL);
		}

		return new ComparisonCondition($this->normalizeExpression($left), ComparisonOperator::NEQ, $this->normalizeOperand($right, 'comparison'));
	}

	public function gt(ValueExpressionInterface|SelectQuery $left, mixed $right): ComparisonCondition
	{
		return new ComparisonCondition($this->normalizeExpression($left), ComparisonOperator::GT, $this->normalizeOrderedOperand($right, 'gt'));
	}

	public function gte(ValueExpressionInterface|SelectQuery $left, mixed $right): ComparisonCondition
	{
		return new ComparisonCondition($this->normalizeExpression($left), ComparisonOperator::GTE, $this->normalizeOrderedOperand($right, 'gte'));
	}

	public function lt(ValueExpressionInterface|SelectQuery $left, mixed $right): ComparisonCondition
	{
		return new ComparisonCondition($this->normalizeExpression($left), ComparisonOperator::LT, $this->normalizeOrderedOperand($right, 'lt'));
	}

	public function lte(ValueExpressionInterface|SelectQuery $left, mixed $right): ComparisonCondition
	{
		return new ComparisonCondition($this->normalizeExpression($left), ComparisonOperator::LTE, $this->normalizeOrderedOperand($right, 'lte'));
	}

	public function like(ValueExpressionInterface|SelectQuery $expression, mixed $pattern): ComparisonCondition
	{
		return new ComparisonCondition(
			$this->normalizeExpression($expression),
			ComparisonOperator::LIKE,
			$this->normalizeOrderedOperand($pattern, 'like'),
		);
	}

	public function notLike(ValueExpressionInterface|SelectQuery $expression, mixed $pattern): ComparisonCondition
	{
		return new ComparisonCondition(
			$this->normalizeExpression($expression),
			ComparisonOperator::NOT_LIKE,
			$this->normalizeOrderedOperand($pattern, 'notLike'),
		);
	}

	public function contains(ValueExpressionInterface|SelectQuery $expression, string $value): ComparisonCondition
	{
		return new ComparisonCondition(
			$this->normalizeExpression($expression),
			ComparisonOperator::LIKE,
			new LiteralExpression('%' . $value . '%'),
		);
	}

	public function notContains(ValueExpressionInterface|SelectQuery $expression, string $value): ComparisonCondition
	{
		return new ComparisonCondition(
			$this->normalizeExpression($expression),
			ComparisonOperator::NOT_LIKE,
			new LiteralExpression('%' . $value . '%'),
		);
	}

	public function startsWith(ValueExpressionInterface|SelectQuery $expression, string $value): ComparisonCondition
	{
		return new ComparisonCondition(
			$this->normalizeExpression($expression),
			ComparisonOperator::LIKE,
			new LiteralExpression($value . '%'),
		);
	}

	public function endsWith(ValueExpressionInterface|SelectQuery $expression, string $value): ComparisonCondition
	{
		return new ComparisonCondition(
			$this->normalizeExpression($expression),
			ComparisonOperator::LIKE,
			new LiteralExpression('%' . $value),
		);
	}

	public function count(ValueExpressionInterface|StarExpression $expression): AggregateExpression
	{
		return new AggregateExpression(AggregateFunction::COUNT, $expression);
	}

	public function countDistinct(ValueExpressionInterface $expression): AggregateExpression
	{
		return new AggregateExpression(AggregateFunction::COUNT_DISTINCT, $expression);
	}

	public function sum(ValueExpressionInterface $expression): AggregateExpression
	{
		return new AggregateExpression(AggregateFunction::SUM, $expression);
	}

	public function avg(ValueExpressionInterface $expression): AggregateExpression
	{
		return new AggregateExpression(AggregateFunction::AVG, $expression);
	}

	public function min(ValueExpressionInterface $expression): AggregateExpression
	{
		return new AggregateExpression(AggregateFunction::MIN, $expression);
	}

	public function max(ValueExpressionInterface $expression): AggregateExpression
	{
		return new AggregateExpression(AggregateFunction::MAX, $expression);
	}

	public function upper(mixed $expression): ValueOperationExpression
	{
		return new ValueOperationExpression(
			ValueOperation::UPPER,
			[$this->normalizeOperand($expression, 'value operation')],
		);
	}

	public function lower(mixed $expression): ValueOperationExpression
	{
		return new ValueOperationExpression(
			ValueOperation::LOWER,
			[$this->normalizeOperand($expression, 'value operation')],
		);
	}

	public function concat(mixed ...$arguments): ValueOperationExpression
	{
		return new ValueOperationExpression(ValueOperation::CONCAT, $this->normalizeOperationArguments($arguments));
	}

	public function coalesce(mixed ...$arguments): ValueOperationExpression
	{
		return new ValueOperationExpression(ValueOperation::COALESCE, $this->normalizeOperationArguments($arguments));
	}

	public function add(mixed ...$arguments): ValueOperationExpression
	{
		return new ValueOperationExpression(ValueOperation::ADD, $this->normalizeOperationArguments($arguments));
	}

	public function asc(ValueExpressionInterface|SelectQuery $expression): Sort
	{
		return new Sort($this->normalizeExpression($expression), SortDirection::ASC);
	}

	public function desc(ValueExpressionInterface|SelectQuery $expression): Sort
	{
		return new Sort($this->normalizeExpression($expression), SortDirection::DESC);
	}

	public function and(ConditionInterface ...$conditions): LogicalCondition
	{
		return new LogicalCondition(LogicalOperator::AND, $conditions);
	}

	public function or(ConditionInterface ...$conditions): LogicalCondition
	{
		return new LogicalCondition(LogicalOperator::OR, $conditions);
	}

	public function not(ConditionInterface $condition): NotCondition
	{
		return new NotCondition($condition);
	}

	public function isNull(ValueExpressionInterface $expression): NullCondition
	{
		return new NullCondition($expression, NullOperator::IS_NULL);
	}

	public function isNotNull(ValueExpressionInterface $expression): NullCondition
	{
		return new NullCondition($expression, NullOperator::IS_NOT_NULL);
	}

	public function exists(SelectQuery $query): ExistsCondition
	{
		return new ExistsCondition($query);
	}

	public function notExists(SelectQuery $query): ExistsCondition
	{
		return new ExistsCondition($query, true);
	}

	/**
	 * @param non-empty-list<mixed>|SelectQuery $set
	 */
	public function in(ValueExpressionInterface|SelectQuery $expression, array|SelectQuery $set): InCondition
	{
		return new InCondition(
			$this->normalizeExpression($expression),
			$this->normalizeInSet($set),
		);
	}

	/**
	 * @param non-empty-list<mixed>|SelectQuery $set
	 */
	public function notIn(ValueExpressionInterface|SelectQuery $expression, array|SelectQuery $set): InCondition
	{
		return new InCondition(
			$this->normalizeExpression($expression),
			$this->normalizeInSet($set),
			true,
		);
	}

	public function matchKeys(
		QuerySourceInterface $left,
		QuerySourceInterface $right,
		RelationKeyPairing $pairing,
	): ConditionInterface {
		$comparisons = [];

		foreach ($pairing->getPairs() as $pair) {
			$comparisons[] = $this->eq(
				$left->field($pair['left']),
				$right->field($pair['right']),
			);
		}

		return count($comparisons) === 1 ? $comparisons[0] : $this->and(...$comparisons);
	}

	/**
	 * @param list<string>|RelationKeyPairing $fields
	 * @param list<scalar|array<array-key, mixed>> $tuples
	 */
	public function inKeys(
		QuerySourceInterface $source,
		array|RelationKeyPairing $fields,
		array $tuples,
		bool $canonical = false,
	): ConditionInterface {
		if ($tuples === []) {
			throw new InvalidArgumentException('ExpressionFactory::inKeys() requires a non-empty tuple list.');
		}

		if ($fields instanceof RelationKeyPairing) {
			$targetFields = $fields->getRightFields();
			$tupleFields = $fields->getLeftFields();
		} else {
			if ($fields === [] || ! array_is_list($fields)) {
				throw new InvalidArgumentException('ExpressionFactory::inKeys() requires a non-empty list of field names.');
			}
			foreach ($fields as $field) {
				if (! is_string($field) || trim($field) === '') {
					throw new InvalidArgumentException('ExpressionFactory::inKeys() requires non-empty string field names.');
				}
			}
			$targetFields = $tupleFields = $fields;
		}

		$arity = count($targetFields);
		if ($arity === 1) {
			$values = [];
			foreach ($tuples as $tuple) {
				$value = $this->extractSingleKeyValue($tupleFields[0], $tuple);
				$values[] = $canonical ? new RecordLiteral($value) : $value;
			}

			return $this->in($source->field($targetFields[0]), $values);
		}

		$predicates = [];
		foreach ($tuples as $tuple) {
			if (! is_array($tuple)) {
				throw new InvalidArgumentException(sprintf(
					'Composite key lookup for "%s" requires array tuples.',
					implode(', ', $tupleFields),
				));
			}

			$comparisons = [];
			if (array_is_list($tuple)) {
				if (count($tuple) !== $arity) {
					throw new InvalidArgumentException(sprintf(
						'Composite key tuple must contain exactly %d values for "%s".',
						$arity,
						implode(', ', $tupleFields),
					));
				}
				for ($i = 0; $i < $arity; ++$i) {
					if (! is_scalar($tuple[$i])) {
						throw new InvalidArgumentException(sprintf(
							'Key value for "%s" must be scalar.',
							$tupleFields[$i],
						));
					}
					$comparisons[] = $this->eq($source->field($targetFields[$i]), $canonical ? new RecordLiteral($tuple[$i]) : $tuple[$i]);
				}
			} else {
				for ($i = 0; $i < $arity; ++$i) {
					$name = $tupleFields[$i];
					if (! array_key_exists($name, $tuple)) {
						throw new InvalidArgumentException(sprintf(
							'Key tuple is missing field "%s".',
							$name,
						));
					}
					if (! is_scalar($tuple[$name])) {
						throw new InvalidArgumentException(sprintf(
							'Key value for "%s" must be scalar.',
							$name,
						));
					}
					$comparisons[] = $this->eq($source->field($targetFields[$i]), $canonical ? new RecordLiteral($tuple[$name]) : $tuple[$name]);
				}
			}

			$predicates[] = $this->and(...$comparisons);
		}

		return count($predicates) === 1 ? $predicates[0] : $this->or(...$predicates);
	}

	private function extractSingleKeyValue(string $field, mixed $tuple): mixed
	{
		if (is_scalar($tuple)) {
			return $tuple;
		}

		if (is_array($tuple)) {
			if (array_key_exists($field, $tuple)) {
				if (! is_scalar($tuple[$field])) {
					throw new InvalidArgumentException(sprintf(
						'Key value for "%s" must be scalar.',
						$field,
					));
				}

				return $tuple[$field];
			}

			if (array_is_list($tuple) && count($tuple) === 1 && is_scalar($tuple[0])) {
				return $tuple[0];
			}
		}

		throw new InvalidArgumentException(sprintf(
			'Key value for "%s" must be a scalar, 1-element scalar list, or associative array containing "%s".',
			$field,
			$field,
		));
	}

	private function normalizeOrderedOperand(mixed $operand, string $method): ValueExpressionInterface
	{
		if ($operand === null) {
			throw new InvalidArgumentException(sprintf('ExpressionFactory::%s() does not accept null.', $method));
		}

		return $this->normalizeOperand($operand, 'comparison');
	}

	private function normalizeExpression(ValueExpressionInterface|SelectQuery $expression): ValueExpressionInterface
	{
		return ExpressionOperandNormalizer::normalizeExpression($expression);
	}

	private function normalizeOperand(mixed $operand, string $context): ValueExpressionInterface
	{
		return ExpressionOperandNormalizer::normalize($operand, $context);
	}

	/**
	 * @param non-empty-list<mixed>|SelectQuery $set
	 * @return non-empty-list<ValueExpressionInterface>|SubqueryExpression
	 */
	private function normalizeInSet(array|SelectQuery $set): array|SubqueryExpression
	{
		if ($set instanceof SelectQuery) {
			return new SubqueryExpression($set);
		}

		if ($set === []) {
			throw new InvalidArgumentException('ExpressionFactory::in() requires a non-empty set.');
		}

		$normalized = [];

		foreach ($set as $value) {
			if ($value === null) {
				throw new InvalidArgumentException('ExpressionFactory::in() does not accept null inside literal lists.');
			}

			if ($value instanceof SelectQuery || $value instanceof SubqueryExpression) {
				throw new InvalidArgumentException('ExpressionFactory::in() does not accept subqueries inside literal lists.');
			}

			$normalized[] = $this->normalizeOperand($value, 'IN set');
		}

		return $normalized;
	}

	/**
	 * @param list<mixed> $arguments
	 * @return list<ValueExpressionInterface>
	 */
	private function normalizeOperationArguments(array $arguments): array
	{
		return array_map(
			fn (mixed $argument): ValueExpressionInterface => $this->normalizeOperand($argument, 'value operation'),
			$arguments,
		);
	}
}
