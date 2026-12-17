<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabasePlatformInterface;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Database\Sql\Dialect\DialectInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\DerivedOutputColumns;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;

/**
 * @internal
 */
final class SqlQueryCompiler
{
	private readonly SqlExpressionCompiler $expressions;

	public function __construct(
		private readonly DialectInterface $dialect,
		DatabasePlatformInterface $platform,
		ConversionGateway $gateway,
		private readonly string $tablePrefix = '',
	) {
		$this->expressions = new SqlExpressionCompiler(
			$dialect,
			$gateway,
			$platform,
			$this->compileNestedQuery(...),
		);
	}

	public static function forConnection(
		ConnectionInterface $connection,
		?DialectInterface $dialect = null,
		?ConversionGateway $gateway = null,
	): self {
		return new self(
			$dialect ?? DialectFactory::forConnection($connection),
			$connection,
			$gateway ?? ConversionGateway::createDefault(),
			$connection->tablePrefix(),
		);
	}

	public function getExpressionCompiler(): SqlExpressionCompiler
	{
		return $this->expressions;
	}

	public function compile(SelectQuery $query, ?int $maxRows = null): CompiledQuery
	{
		$context = new SqlTranslationContext($query);

		return $context->within($query, function () use ($query, $context, $maxRows): CompiledQuery {
			[$sql, , $columns] = $this->compileSelect($query, $context, true, maxRows: $maxRows);

			return new CompiledQuery($sql->sql(), $sql->parameters(), $columns);
		});
	}

	/**
	 * @return array{0: list<SqlFragment>, 1: list<SqlResultColumn>}
	 */
	private function translateSelections(
		SelectQuery $query,
		SqlTranslationContext $context,
		bool $root,
		bool $derived = false,
	): array {
		$selections = $query->getSelections()->getAll();

		$columns = [];
		$resultColumns = [];
		$publicNames = [];
		$starBackendNames = [];
		$implicitCounter = 0;

		if ($derived) {
			DerivedOutputColumns::assertUniqueNames($query);
		}

		if ($root) {
			foreach ($selections as $selection) {
				$selectionExpression = $selection->getExpression();
				$expression = $selectionExpression instanceof AliasedExpression
					? $selectionExpression->getExpression()
					: $selectionExpression;
				if ($expression instanceof StarExpression) {
					$logicalNames = [];
					foreach ($this->starResultColumns($expression) as $column) {
						$logicalNames[] = $column->logicalName();
					}
					foreach ($this->starBackendFields($expression->getSource()) as $name) {
						$starBackendNames[$name] = true;
					}
				} else {
					$logicalNames = [$this->resolveRootResultName($query, $selection, $expression)];
				}

				foreach ($logicalNames as $logicalName) {
					if (isset($publicNames[$logicalName])) {
						throw UnsupportedQueryException::forQuery($query, sprintf(
							"duplicate root result name '%s' is not supported",
							$logicalName,
						));
					}

					$publicNames[$logicalName] = true;
				}
			}
		}

		$usedNames = $publicNames + $starBackendNames;
		foreach ($selections as $selection) {
			$selectionExpression = $selection->getExpression();
			$aliased = $selectionExpression instanceof AliasedExpression;
			$expression = $aliased ? $selectionExpression->getExpression() : $selectionExpression;
			$backendName = null;

			if ($expression instanceof StarExpression) {
				foreach ($this->expandStar($expression, $context, $root, $derived) as $column) {
					$columns[] = $column;
				}

				if ($root) {
					foreach ($this->starResultColumns($expression) as $resultColumn) {
						$resultColumns[] = $resultColumn;
					}
				}

				continue;
			}

			if ($root) {
				$logicalName = $this->resolveRootResultName($query, $selection, $expression);
				$backendName = isset($starBackendNames[$logicalName])
					? $this->allocateImplicitAlias($usedNames, $implicitCounter)
					: $logicalName;
				$resultColumns[] = new SqlResultColumn(
					$backendName,
					$logicalName,
					$expression instanceof FieldRef || $expression instanceof SourceFieldExpression ? $expression->getField() : null,
				);
			}

			$sql = $this->expressions->translateExpression($expression, $context);

			if ($root || $aliased || $derived) {
				$alias = $backendName
					?? ($aliased
						? $selectionExpression->getAlias()
						: (DerivedOutputColumns::expressionOutputName($expression) ?? $selection->getSelectionKey()));

				$columns[] = SqlFragment::withParameters(
					$sql->sql() . ' AS ' . $this->expressions->quote($alias),
					$sql->parameters(),
				);
			} else {
				$columns[] = $sql;
			}
		}

		return [$columns, $resultColumns];
	}

	/**
	 * @param array<string, true> $usedNames
	 */
	private function allocateImplicitAlias(array &$usedNames, int &$counter): string
	{
		do {
			$alias = sprintf('__ondata_implicit_%d', $counter++);
		} while (isset($usedNames[$alias]));

		$usedNames[$alias] = true;

		return $alias;
	}

	private function resolveRootResultName(
		SelectQuery $query,
		SelectionItem $selection,
		ValueExpressionInterface $expression,
	): string {
		$selectionExpression = $selection->getExpression();

		if ($selectionExpression instanceof AliasedExpression) {
			return $selection->getSelectionKey();
		}

		if ($expression instanceof FieldRef) {
			$path = $expression->getPath();

			return count($path) === 1
				? $selection->getSelectionKey()
				: implode('.', $path);
		}

		if ($expression instanceof SourceFieldExpression) {
			return $expression->getName();
		}

		throw UnsupportedQueryException::forQuery(
			$query,
			'unaliased computed, aggregate, and subquery root selections are not supported',
		);
	}

	/**
	 * @return list<SqlFragment>
	 */
	private function expandStar(
		StarExpression $expression,
		SqlTranslationContext $context,
		bool $root,
		bool $derived,
	): array {
		$source = $expression->getSource();
		$alias = $context->aliasFor($source);
		$shouldExpand = ($derived && $source instanceof SelectQuery && $source->getFrom() instanceof CollectionInterface)
			|| ($root && $source instanceof DerivedSelectQuery);

		if (! $shouldExpand) {
			return [SqlFragment::raw($this->expressions->quote($alias) . '.*')];
		}

		$columns = [];

		foreach ($this->starResultColumns($expression) as $column) {
			$columns[] = SqlFragment::raw(
				$this->expressions->quoteQualified($alias, $column->backendName())
				. ' AS '
				. $this->expressions->quote($column->logicalName()),
			);
		}

		return $columns;
	}

	/** @return list<string> */
	private function starBackendFields(QuerySourceInterface $source): array
	{
		$from = $source instanceof SelectQuery ? $source->getFrom() : $source;
		if ($from instanceof DerivedSelectQuery) {
			return $from->selectionNames();
		}

		$collection = $from instanceof Join || $from instanceof RelationRef ? $from->getCollection() : $from;
		$names = [];
		if ($collection instanceof CollectionInterface) {
			foreach ($collection->getFields() as $field) {
				$names[] = $field->getColumn();
			}
		}

		return $names;
	}

	/**
	 * @return list<SqlResultColumn>
	 */
	private function starResultColumns(StarExpression $expression): array
	{
		$source = $expression->getSource();

		if ($source instanceof SelectQuery && ! $source->isDerivedSource()) {
			$columns = [];

			foreach ($source->getCollection()->getVisibleFields() as $fieldName) {
				$field = $source->getCollection()->getField($fieldName);
				$columns[] = new SqlResultColumn($field->getColumn(), $field->getName(), $field);
			}

			return $columns;
		}

		if ($source instanceof SelectQuery || $source instanceof DerivedSelectQuery) {
			return array_map(
				static fn (string $name): SqlResultColumn => new SqlResultColumn($name, $name),
				$this->derivedSelectionNames($source),
			);
		}

		return [];
	}

	/**
	 * @return list<string>
	 */
	private function derivedSelectionNames(SelectQuery|DerivedSelectQuery $source): array
	{
		if ($source instanceof DerivedSelectQuery) {
			return DerivedOutputColumns::names($source->getInnerQuery());
		}

		return DerivedOutputColumns::names($source);
	}

	private function compileNestedQuery(
		SelectQuery $query,
		SqlTranslationContext $context,
		QueryUsage $usage,
	): SqlFragment {
		return $context->within($query, function () use ($query, $context, $usage): SqlFragment {
			[$sql, $selectionCount] = $this->compileSelect($query, $context, false);

			if ($usage === QueryUsage::SCALAR_SUBQUERY || $usage === QueryUsage::IN_SUBQUERY) {
				if ($selectionCount !== 1) {
					throw UnsupportedQueryException::forQuery(
						$query,
						$usage === QueryUsage::SCALAR_SUBQUERY
							? 'scalar subqueries require exactly one selection'
							: 'IN subqueries require exactly one selection',
					);
				}
			}

			return SqlFragment::withParameters('(' . $sql->sql() . ')', $sql->parameters());
		});
	}

	/**
	 * @return array{SqlFragment, int, list<SqlResultColumn>}
	 */
	private function compileSelect(
		SelectQuery $query,
		SqlTranslationContext $context,
		bool $root,
		bool $derived = false,
		?int $maxRows = null,
	): array {
		$from = $this->fromSource($query, $context);
		[$selections, $resultColumns] = $this->translateSelections($query, $context, $root, $derived);
		$condition = fn (ConditionInterface $condition): SqlFragment => $this->expressions->translateCondition($condition, $context);
		$where = array_map($condition, $query->getConditions());
		if (! $query->isDerivedSource()) {
			array_push($where, ...$this->translateScopeConditions($query, $context));
		}
		$groups = array_map(
			fn (ValueExpressionInterface $expression): SqlFragment => $this->expressions->translateExpression($expression, $context),
			$query->getGroups(),
		);
		$having = array_map($condition, $query->getHavingConditions());
		$sorts = array_map(fn (Sort $sort): SqlFragment => $this->expressions->translateSort($sort, $context), $query->getSorts());
		$joins = $this->translateJoins($query, $context);

		$limit = $query->getLimit();
		if ($maxRows !== null) {
			$limit = $limit === null ? $maxRows : min($limit, $maxRows);
		}

		$parts = [
			$this->dialect->compileSelectPrefix($limit),
			SqlFragment::join(', ', $selections === [] ? [SqlFragment::raw($root ? '*' : '1')] : $selections),
			SqlFragment::raw('FROM'),
			$from,
			...$joins,
		];
		foreach ([
			['WHERE', ' AND ', $where],
			['GROUP BY', ', ', $groups],
			['HAVING', ' AND ', $having],
			['ORDER BY', ', ', $sorts],
		] as [$keyword, $separator, $fragments]) {
			if ($fragments !== []) {
				$parts[] = SqlFragment::raw($keyword);
				$parts[] = SqlFragment::join($separator, $fragments);
			}
		}

		$pagination = $this->dialect->compileLimitOffset($limit, $query->getOffset(), $sorts !== [], ! $root);
		if ($pagination->sql() !== '') {
			$parts[] = $pagination;
		}

		return [SqlFragment::join(' ', $parts), count($selections), $resultColumns];
	}

	private function fromSource(SelectQuery $query, SqlTranslationContext $context): SqlFragment
	{
		$from = $query->getFrom();
		if ($from instanceof DerivedSelectQuery) {
			$innerQuery = $from->getInnerQuery();
			$inner = $context->within(
				$innerQuery,
				fn (): SqlFragment => $this->compileSelect($innerQuery, $context, false, true)[0],
			);

			return SqlFragment::withParameters(
				'(' . $inner->sql() . ') AS ' . $this->expressions->quote($from->getAlias()),
				$inner->parameters(),
			);
		}

		if (! $from instanceof CollectionInterface) {
			throw UnsupportedQueryException::forQuery($query, 'query source must be a collection or aliased subquery');
		}

		return SqlFragment::raw(
			$this->physicalTable($from) . ' AS ' . $this->expressions->quote($context->aliasFor($query)),
		);
	}

	private function physicalTable(CollectionInterface $collection): string
	{
		$table = $collection->getTable();

		return $this->dialect->quoteTable($table !== '' ? $table : $collection->getName(), $this->tablePrefix);
	}

	/** @return list<SqlFragment> */
	private function translateJoins(SelectQuery $query, SqlTranslationContext $context): array
	{
		$scopeContext = $context->scopeContext();
		$joins = [];
		foreach ($query->getJoins() as $join) {
			$type = match ($join->effectiveType($scopeContext)) {
				JoinType::INNER => 'INNER',
				JoinType::LEFT => 'LEFT',
			};
			$alias = $this->expressions->quote($context->aliasFor($join));
			$conditions = $this->translateJoinConditions($query, $join, $context);
			$joins[] = SqlFragment::withParameters(
				$type . ' JOIN ' . $this->physicalTable($join->getCollection()) . ' AS ' . $alias . ' ON ' . $conditions->sql(),
				$conditions->parameters(),
			);
		}

		return $joins;
	}

	/**
	 * @param list<SqlFragment> $fragments
	 * @return list<SqlFragment>
	 */
	private function parenthesize(array $fragments): array
	{
		return array_map(
			static fn (SqlFragment $fragment): SqlFragment => SqlFragment::withParameters(
				'(' . $fragment->sql() . ')',
				$fragment->parameters(),
			),
			$fragments,
		);
	}

	private function translateJoinConditions(
		SelectQuery $query,
		Join $join,
		SqlTranslationContext $context,
	): SqlFragment {
		$conditions = $join->getConditions();

		if ($conditions === []) {
			throw UnsupportedQueryException::forQuery(
				$query,
				sprintf('Join "%s" requires at least one ON condition.', $join->getName()),
			);
		}

		$fragments = array_map(
			fn (ConditionInterface $condition): SqlFragment => $this->expressions->translateCondition($condition, $context, $join),
			$conditions,
		);
		array_push($fragments, ...$this->translateScopeConditions($join, $context, $join));

		return SqlFragment::join(' AND ', $this->parenthesize($fragments));
	}

	/**
	 * @return list<SqlFragment>
	 */
	private function translateScopeConditions(
		SelectQuery|Join $source,
		SqlTranslationContext $context,
		?Join $joinContext = null,
	): array {
		$collection = $source->getCollection();
		$scopeContext = $context->scopeContext();
		$usesRoot = $scopeContext->usesRootScopesFor($source);
		$fragments = [];

		foreach ($scopeContext->activeForSource($source) as $scope) {
			$fragments[] = $context->withinScope(
				$collection,
				$scope,
				fn (): SqlFragment => $this->expressions->translateCondition(
					$scope->condition($source),
					$context,
					$joinContext,
				),
				$usesRoot,
			);
		}

		return $fragments;
	}
}
