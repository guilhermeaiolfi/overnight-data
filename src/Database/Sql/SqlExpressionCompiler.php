<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

use Closure;
use ON\Data\Database\DatabasePlatformInterface;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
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
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\AggregateExpression;
use ON\Data\Query\Expression\AggregateFunction;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\Expression\LiteralExpression;
use ON\Data\Query\Expression\RawSqlExpression;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Expression\ValueOperation;
use ON\Data\Query\Expression\ValueOperationExpression;
use ON\Data\Query\Expression\WindowFunctionExpression;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Join;
use ON\Data\Query\QueryFunction\FunctionArgumentException;
use ON\Data\Query\QueryFunction\FunctionArguments;
use ON\Data\Query\QueryFunction\InvalidQueryFunctionException;
use ON\Data\Query\QueryFunction\QueryFunctionInterface;
use ON\Data\Query\QueryFunction\Standard\Temporal\AbstractDatePartFunction;
use ON\Data\Query\QueryFunction\Standard\Temporal\DateValue;
use ON\Data\Query\QueryFunction\UnsupportedQueryFunctionException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\Sort\SortDirection;

/**
 * Compiles query expressions, conditions, and sorts into parameterized SQL fragments.
 *
 * @internal
 */
final readonly class SqlExpressionCompiler
{
	/**
	 * @param (Closure(SelectQuery, SqlTranslationContext, QueryUsage): SqlFragment)|null $subqueryCompiler
	 */
	public function __construct(
		private DialectInterface $dialect,
		private ConversionGateway $gateway,
		private ?DatabasePlatformInterface $platform = null,
		private ?Closure $subqueryCompiler = null,
	) {
	}

	public function compileCondition(
		ConditionInterface $condition,
		FieldSourceInterface $outerSource,
		string $outerQualifier,
	): SqlFragment {
		return $this->translateCondition($condition, new SqlTranslationContext(null, $outerSource, $outerQualifier));
	}

	public function translateCondition(
		ConditionInterface $condition,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		return match (true) {
			$condition instanceof ComparisonCondition => $this->translateComparison($condition, $context, $joinContext),
			$condition instanceof NullCondition => $this->translateNullCondition($condition, $context, $joinContext),
			$condition instanceof LogicalCondition => $this->translateLogical($condition, $context, $joinContext),
			$condition instanceof NotCondition => $this->wrapSql(
				'NOT (%s)',
				[$this->translateCondition($condition->getCondition(), $context, $joinContext)],
			),
			$condition instanceof InCondition => $this->translateIn($condition, $context, $joinContext),
			$condition instanceof ExistsCondition => $this->translateExists($condition, $context),
			default => throw $context->unsupported('unknown condition type'),
		};
	}

	public function translateExpression(
		ValueExpressionInterface $expression,
		SqlTranslationContext $context,
		?FieldInterface $literalFieldContext = null,
		?Join $joinContext = null,
	): SqlFragment {
		return match (true) {
			$expression instanceof FieldRef => $this->translateFieldRef($expression, $context, $joinContext),
			$expression instanceof SourceFieldExpression => $this->translateSourceField($expression, $context),
			$expression instanceof LiteralExpression => $this->translateLiteral($expression, $literalFieldContext),
			$expression instanceof RawSqlExpression => $this->translateRawSql($expression),
			$expression instanceof AggregateExpression => $this->translateAggregate($expression, $context, $joinContext),
			$expression instanceof ValueOperationExpression => $this->translateValueOperation($expression, $context, $joinContext),
			$expression instanceof WindowFunctionExpression => $this->translateWindowFunction($expression, $context, $joinContext),
			$expression instanceof FunctionCallExpression => $this->translateFunctionCall($expression, $context, $joinContext),
			$expression instanceof SubqueryExpression => $this->compileSubquery(
				$expression->getQuery(),
				$context,
				QueryUsage::SCALAR_SUBQUERY,
			),
			default => throw $context->unsupported('unknown value expression type'),
		};
	}

	public function translateSort(Sort $sort, SqlTranslationContext $context, ?Join $joinContext = null): SqlFragment
	{
		$expression = $this->translateExpression($sort->getExpression(), $context, null, $joinContext);

		return SqlFragment::withParameters(
			$expression->sql() . ($sort->getDirection() === SortDirection::ASC ? ' ASC' : ' DESC'),
			$expression->parameters(),
		);
	}

	public function quote(string $identifier): string
	{
		return $this->dialect->quoteIdentifier($identifier);
	}

	public function quoteQualified(string ...$identifiers): string
	{
		return implode('.', array_map($this->quote(...), $identifiers));
	}

	private function translateComparison(
		ComparisonCondition $condition,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$left = $condition->getLeft();
		$right = $condition->getRight();

		$leftSql = $this->translateExpression($left, $context, null, $joinContext);
		$rightSql = $this->translateExpression(
			$right,
			$context,
			$left instanceof FieldRef && $right instanceof LiteralExpression ? $left->getField() : null,
			$joinContext,
		);

		return $this->wrapSql(
			'%s %s %s',
			[
				$leftSql,
				SqlFragment::raw(match ($condition->getOperator()) {
					ComparisonOperator::EQ => '=',
					ComparisonOperator::NEQ => '!=',
					ComparisonOperator::GT => '>',
					ComparisonOperator::GTE => '>=',
					ComparisonOperator::LT => '<',
					ComparisonOperator::LTE => '<=',
					ComparisonOperator::LIKE => 'LIKE',
					ComparisonOperator::NOT_LIKE => 'NOT LIKE',
				}),
				$rightSql,
			],
		);
	}

	private function translateLogical(
		LogicalCondition $condition,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$operator = $condition->getOperator() === LogicalOperator::AND ? ' AND ' : ' OR ';
		$parts = array_map(
			fn (ConditionInterface $nested): SqlFragment => $this->translateCondition($nested, $context, $joinContext),
			$condition->getConditions(),
		);

		$sql = '(' . implode(
			$operator,
			array_map(static fn (SqlFragment $fragment): string => $fragment->sql(), $parts),
		) . ')';

		return SqlFragment::withParameters($sql, $this->mergeParameters($parts));
	}

	private function translateNullCondition(
		NullCondition $condition,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$expression = $this->translateExpression($condition->getExpression(), $context, null, $joinContext);

		return SqlFragment::withParameters(
			sprintf(
				'%s %s',
				$expression->sql(),
				$condition->getOperator() === NullOperator::IS_NULL ? 'IS NULL' : 'IS NOT NULL',
			),
			$expression->parameters(),
		);
	}

	private function translateIn(
		InCondition $condition,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$expression = $this->translateExpression($condition->getExpression(), $context, null, $joinContext);
		$operator = $condition->isNegated() ? 'NOT IN' : 'IN';

		if ($condition->getSet() instanceof SubqueryExpression) {
			$subquery = $this->compileSubquery($condition->getSet()->getQuery(), $context, QueryUsage::IN_SUBQUERY);

			return $this->wrapSql(
				'%s %s %s',
				[$expression, SqlFragment::raw($operator), $subquery],
			);
		}

		$field = $condition->getExpression() instanceof FieldRef ? $condition->getExpression()->getField() : null;
		$items = array_map(
			fn (ValueExpressionInterface $item): SqlFragment => $this->translateExpression(
				$item,
				$context,
				$field !== null && $item instanceof LiteralExpression ? $field : null,
				$joinContext,
			),
			$condition->getSet(),
		);

		return SqlFragment::withParameters(
			sprintf(
				'%s %s (%s)',
				$expression->sql(),
				$operator,
				implode(', ', array_map(static fn (SqlFragment $fragment): string => $fragment->sql(), $items)),
			),
			array_merge($expression->parameters(), $this->mergeParameters($items)),
		);
	}

	private function translateExists(ExistsCondition $condition, SqlTranslationContext $context): SqlFragment
	{
		$subquery = $this->compileSubquery($condition->getQuery(), $context, QueryUsage::EXISTS_SUBQUERY);

		return $this->wrapSql(
			'%s %s',
			[
				SqlFragment::raw($condition->isNegated() ? 'NOT EXISTS' : 'EXISTS'),
				$subquery,
			],
		);
	}

	private function translateFunctionCall(
		FunctionCallExpression $expression,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		return $context->withinFunction($expression, function () use ($expression, $context, $joinContext): SqlFragment {
			$function = $expression->getFunction();
			$implementation = new $function();

			if (! $implementation instanceof QueryFunctionInterface) {
				throw InvalidQueryFunctionException::mustImplement($function);
			}

			if ($implementation instanceof DateValue || $implementation instanceof AbstractDatePartFunction) {
				$arguments = $expression->getArguments();
				if (count($arguments) !== 1) {
					throw FunctionArgumentException::arity($function, 1, count($arguments));
				}

				$value = $this->translateExpression($arguments[0], $context, null, $joinContext);
				$sql = $implementation instanceof DateValue
					? $this->dialect->compileDate($value->sql())
					: $this->dialect->compileExtract($implementation->part(), $value->sql());
				if ($sql === null) {
					throw UnsupportedQueryFunctionException::forPlatform(
						$function,
						$this->dialect->family(),
					);
				}

				return SqlFragment::withParameters($sql, $value->parameters());
			}

			$platform = $this->platform ?? throw $context->unsupported('Custom query functions require a database platform.');
			$compilationContext = new SqlFunctionCompilationContext(
				$this,
				$context,
				$platform,
				$joinContext,
			);

			$compiled = $implementation->compile(
				$compilationContext,
				new FunctionArguments($expression->getArguments()),
			);

			return SqlFragment::withParameters(
				$compiled->getSql(),
				$compiled->getParameters(),
			);
		});
	}

	private function translateRawSql(RawSqlExpression $expression): SqlFragment
	{
		return SqlFragment::withParameters(
			$expression->getSql(),
			$expression->getParameters(),
		);
	}

	private function translateFieldRef(
		FieldRef $field,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$fieldSource = $field->getSource();
		if ($context->isOuterSource($fieldSource)) {
			$qualifier = $context->outerQualifier();
			if ($qualifier === null) {
				throw $context->unsupported(sprintf("Field '%s' has no outer qualifier.", $field->getName()));
			}

			return SqlFragment::raw($qualifier . '.' . $this->quote($field->getField()->getColumn()));
		}

		$context->assertAccessible($field);
		if (! $fieldSource instanceof QuerySourceInterface) {
			throw $context->unsupported(sprintf("Field '%s' is referenced outside the active query scope.", $field->getName()));
		}

		$query = $fieldSource->getQuery();

		if (! $context->isCurrent($query) && ! $context->isAncestor($query)) {
			throw $context->unsupported(sprintf("Field '%s' is referenced outside the active query scope.", $field->getName()));
		}

		try {
			$source = $this->resolveFieldSource($fieldSource, $context, $joinContext);
		} catch (RelationLoaderException $exception) {
			throw $context->unsupported($exception->getMessage());
		}

		return SqlFragment::raw($this->quoteQualified(
			$context->aliasFor($source),
			$field->getField()->getColumn(),
		));
	}

	private function translateSourceField(
		SourceFieldExpression $field,
		SqlTranslationContext $context,
	): SqlFragment {
		$context->assertSourceAccessible($field->getSource());

		$source = $field->getSource();

		if (
			$source instanceof SelectQuery
			&& $context->isCurrent($source)
			&& $source->getFrom() instanceof CollectionInterface
			&& $source->getFrom()->hasField($field->getName())
		) {
			return SqlFragment::raw($this->quoteQualified(
				$context->aliasFor($source),
				$source->getFrom()->getField($field->getName())->getColumn(),
			));
		}

		return SqlFragment::raw($this->quoteQualified(
			$context->aliasFor($source),
			$field->getName(),
		));
	}

	private function translateLiteral(LiteralExpression $literal, ?FieldInterface $fieldContext): SqlFragment
	{
		$value = $literal->getValue();

		if ($fieldContext !== null && $value !== null) {
			$value = $this->gateway->to(
				PhpRepresentation::class,
				$value,
				StorageRepresentation::class,
				LeafNodeResolution::fromField($fieldContext),
			);
		}

		return SqlFragment::withParameters('?', [$value]);
	}

	private function translateAggregate(
		AggregateExpression $expression,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		if ($expression->getExpression() instanceof StarExpression) {
			return SqlFragment::raw('COUNT(*)');
		}

		$inner = $this->translateExpression($expression->getExpression(), $context, null, $joinContext);

		$sql = match ($expression->getFunction()) {
			AggregateFunction::COUNT => $expression->getExpression() instanceof StarExpression
				? 'COUNT(*)'
				: 'COUNT(' . $inner->sql() . ')',
			AggregateFunction::COUNT_DISTINCT => 'COUNT(DISTINCT ' . $inner->sql() . ')',
			AggregateFunction::SUM => 'SUM(' . $inner->sql() . ')',
			AggregateFunction::AVG => 'AVG(' . $inner->sql() . ')',
			AggregateFunction::MIN => 'MIN(' . $inner->sql() . ')',
			AggregateFunction::MAX => 'MAX(' . $inner->sql() . ')',
		};

		return SqlFragment::withParameters($sql, $inner->parameters());
	}

	private function translateValueOperation(
		ValueOperationExpression $expression,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$arguments = array_map(
			fn (ValueExpressionInterface $argument): SqlFragment => $this->translateExpression($argument, $context, null, $joinContext),
			$expression->getArguments(),
		);
		$sqlArguments = array_map(static fn (SqlFragment $argument): string => $argument->sql(), $arguments);
		$parameters = $this->mergeParameters($arguments);

		$sql = match ($expression->getOperation()) {
			ValueOperation::UPPER => 'UPPER(' . $sqlArguments[0] . ')',
			ValueOperation::LOWER => 'LOWER(' . $sqlArguments[0] . ')',
			ValueOperation::COALESCE => 'COALESCE(' . implode(', ', $sqlArguments) . ')',
			ValueOperation::ADD => '(' . implode(' + ', $sqlArguments) . ')',
			ValueOperation::CONCAT => $this->dialect->compileConcat($sqlArguments),
		};

		return SqlFragment::withParameters($sql, $parameters);
	}

	private function translateWindowFunction(
		WindowFunctionExpression $expression,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): SqlFragment {
		$window = $expression->getWindow();
		$parts = [];
		$parameters = [];

		if ($window !== null && $window->getPartitionBy() !== []) {
			$partition = SqlFragment::join(', ', array_map(
				fn (ValueExpressionInterface $partition): SqlFragment => $this->translateExpression($partition, $context, null, $joinContext),
				$window->getPartitionBy(),
			));
			$parts[] = 'PARTITION BY ' . $partition->sql();
			array_push($parameters, ...$partition->parameters());
		}

		if ($window !== null && $window->getOrderings() !== []) {
			$order = SqlFragment::join(', ', array_map(
				fn (Sort $sort): SqlFragment => $this->translateSort($sort, $context, $joinContext),
				$window->getOrderings(),
			));
			$parts[] = 'ORDER BY ' . $order->sql();
			array_push($parameters, ...$order->parameters());
		}

		return SqlFragment::withParameters(
			$expression->getFunction()->value . '() OVER (' . implode(' ', $parts) . ')',
			$parameters,
		);
	}

	private function compileSubquery(
		SelectQuery $query,
		SqlTranslationContext $context,
		QueryUsage $usage,
	): SqlFragment {
		if ($this->subqueryCompiler === null) {
			throw $context->unsupported('Subqueries require a SQL query compiler.');
		}

		return ($this->subqueryCompiler)($query, $context, $usage);
	}

	private function resolveFieldSource(
		QuerySourceInterface $source,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): QuerySourceInterface {
		if (! $source instanceof RelationRef) {
			return $source;
		}

		if ($joinContext === null) {
			return $source->getJoinedSource();
		}

		if ($source->hasJoinedSource()) {
			return $source->getJoinedSource();
		}

		$path = implode('.', $source->getPath());

		throw $context->unsupported(sprintf(
			'Join "%s" cannot use unresolved relation path "%s" inside ON conditions.',
			$joinContext->getName(),
			$path,
		));
	}

	/**
	 * @param list<SqlFragment> $fragments
	 * @return list<mixed>
	 */
	private function mergeParameters(array $fragments): array
	{
		$parameters = [];

		foreach ($fragments as $fragment) {
			array_push($parameters, ...$fragment->parameters());
		}

		return $parameters;
	}

	/**
	 * @param list<SqlFragment> $parts
	 */
	private function wrapSql(string $pattern, array $parts): SqlFragment
	{
		$sql = [];
		$parameters = [];

		foreach ($parts as $part) {
			$sql[] = $part->sql();
			array_push($parameters, ...$part->parameters());
		}

		return SqlFragment::withParameters(vsprintf($pattern, $sql), $parameters);
	}
}
