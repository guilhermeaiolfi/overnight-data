<?php

declare(strict_types=1);

namespace ON\Data\Database\Query;

use function array_unique;
use Closure;
use InvalidArgumentException;
use function min;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Query\Condition\ComparisonCondition;
use ON\Data\Query\Condition\ComparisonOperator;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Condition\ExistsCondition;
use ON\Data\Query\Condition\InCondition;
use ON\Data\Query\Condition\LogicalCondition;
use ON\Data\Query\Condition\NotCondition;
use ON\Data\Query\Condition\NullCondition;
use ON\Data\Query\Condition\NullOperator;
use ON\Data\Query\DerivedOutputColumns;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Expression\AggregateExpression;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\FunctionCallExpression;
use ON\Data\Query\Expression\LiteralExpression;
use ON\Data\Query\Expression\RawSqlExpression;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Expression\ValueOperationExpression;
use ON\Data\Query\Expression\WindowFunctionExpression;
use ON\Data\Query\Join;
use ON\Data\Query\QueryFunction\FunctionArgumentException;
use ON\Data\Query\QueryFunction\FunctionArguments;
use ON\Data\Query\QueryFunction\FunctionCompilationException;
use ON\Data\Query\QueryFunction\InvalidQueryFunctionException;
use ON\Data\Query\QueryFunction\QueryFunctionInterface;
use ON\Data\Query\QueryFunction\Standard\Temporal\AbstractDatePartFunction;
use ON\Data\Query\QueryFunction\Standard\Temporal\DateValue;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Schema\SchemaQueryBuilder;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Database\Database;
use ON\Database\Query\Condition\ComparisonCondition as DbComparisonCondition;
use ON\Database\Query\Condition\ComparisonOperator as DbComparisonOperator;
use ON\Database\Query\Condition\ConditionInterface as DbConditionInterface;
use ON\Database\Query\Condition\ExistsCondition as DbExistsCondition;
use ON\Database\Query\Condition\InCondition as DbInCondition;
use ON\Database\Query\Condition\LogicalCondition as DbLogicalCondition;
use ON\Database\Query\Condition\LogicalOperator as DbLogicalOperator;
use ON\Database\Query\Condition\NotCondition as DbNotCondition;
use ON\Database\Query\Condition\NullCondition as DbNullCondition;
use ON\Database\Query\Expr as DbExpr;
use ON\Database\Query\Expression\AliasedExpr as DbAliasedExpr;
use ON\Database\Query\Expression\ColumnExpr as DbColumnExpr;
use ON\Database\Query\Expression\FunctionExpr;
use ON\Database\Query\Expression\RawExpr;
use ON\Database\Query\Expression\SubqueryExpr;
use ON\Database\Query\Expression\ValueExpressionInterface as DbValueExpression;
use ON\Database\Query\Expression\WindowExpr;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Sort\Sort as DbSort;
use ON\Database\Query\Sort\SortDirection as DbSortDirection;
use ON\Database\Query\Tag\TagSet;
use ON\Database\Schema\SchemaNaming;

/** One instance per translation, including the nested statements and their scopes. */
final class SelectTranslator
{
	private TranslationContext $context;

	/** @var array<int, true> */
	private array $activeFunctions = [];

	/** @var array<int, CollectionInterface> */
	private array $bulkRootSources = [];

	/** @var (Closure(CollectionInterface, FieldInterface, string): DbColumnExpr)|null */
	private ?Closure $bulkRootField = null;

	public function __construct(
		private readonly Database $database,
		private readonly ConversionGateway $gateway,
	) {
	}

	/**
	 * Maps logical nodes to typed builder expressions.
	 *
	 * @return array{0: SelectBuilder, 1: list<array{backend: string, logical: string, field: ?FieldInterface}>, 2: SelectQuery}
	 */
	public function translate(SelectQuery $query, ?int $maxRows = null): array
	{
		$this->context = new TranslationContext();

		return $this->statement($query, $maxRows, []);
	}

	/**
	 * Translates a SelectQuery into native ON\Database criteria for bulk UPDATE/DELETE without compiling SQL.
	 *
	 * @param Closure(CollectionInterface, FieldInterface, string): DbColumnExpr $rootField Maps a direct bulk target column.
	 * @return array{
	 *     mode: 'direct',
	 *     conditions: list<array{condition: DbConditionInterface, tags: TagSet, explicit: bool, meta: array<string, mixed>}>,
	 *     userConditions: list<DbConditionInterface>,
	 * }|array{
	 *     mode: 'subquery',
	 *     builder: SelectBuilder,
	 *     userConditions: list<DbConditionInterface>,
	 *     policyTags: list<string>,
	 * }
	 */
	public function translateBulk(SelectQuery $original, Closure $rootField): array
	{
		$from = $original->getFrom();
		if (! $from instanceof CollectionInterface) {
			throw new InvalidArgumentException('Bulk operations do not support DerivedSelectQuery sources.');
		}

		$this->context = new TranslationContext();

		return $this->context->within($original, function () use ($original, $from, $rootField): array {
			$scopeContext = $this->context->scopeContext();
			$resolver = new ImplicitJoinResolver();
			$query = $resolver->resolve($original, $scopeContext);

			if ($query->getJoins() === []) {
				$qualifier = SchemaNaming::tableName($this->database->table($from->getTable())->qualifiedName());
				$sourceTables = [
					\spl_object_id($query) => $qualifier,
					\spl_object_id($original) => $qualifier,
				];
				$this->bulkRootSources = [
					\spl_object_id($query) => $from,
					\spl_object_id($original) => $from,
				];
				$this->bulkRootField = $rootField;

				$conditions = [];
				$userConditions = [];

				try {
					foreach ($query->getConditionList()->getItems() as $item) {
						$scope = $resolver->scopeOf($item);
						$translate = fn () => $this->translateCondition($item->getCondition(), $sourceTables);
						$condition = $scope === null ? $translate() : $this->context->withinScope(
							$from,
							$scope,
							$translate,
							$scopeContext->usesRootScopesFor($original),
						);
						$explicit = $scope === null;
						if ($explicit) {
							$userConditions[] = $condition;
						}
						$conditions[] = [
							'condition' => $condition,
							'tags' => $item->getTagSet(),
							'explicit' => $explicit,
							'meta' => $item->getMeta(),
						];
					}
				} finally {
					$this->bulkRootSources = [];
					$this->bulkRootField = null;
				}

				return [
					'mode' => 'direct',
					'conditions' => $conditions,
					'userConditions' => $userConditions,
				];
			}

			if (! $from->hasPrimaryKey()) {
				throw new InvalidArgumentException('Bulk operations with joins require a primary key on the target collection.');
			}

			$query->getSelections()->clear();
			foreach ($from->getPrimaryKey() as $pkField) {
				$query->select($query->field($pkField));
			}

			[$builder, , , $userConditions, $policyTags] = $this->buildFromResolved(
				$original,
				$query,
				$resolver,
				$scopeContext,
				maxRows: null,
				outerTables: [],
				derived: false,
			);

			return [
				'mode' => 'subquery',
				'builder' => $builder,
				'userConditions' => $userConditions,
				'policyTags' => $policyTags,
			];
		});
	}

	/** @param array<int, string> $outerTables SQL qualifiers keyed by logical source identity. */
	private function statement(SelectQuery $query, ?int $maxRows, array $outerTables, bool $derived = false): array
	{
		return $this->context->within($query, fn () => $this->build($query, $maxRows, $outerTables, $derived));
	}

	private function build(SelectQuery $original, ?int $maxRows, array $outerTables, bool $derived): array
	{
		if ($original->getSelections()->hasObjectSelections()) {
			$original = $this->expandStreamableObjects($original);
		}
		$scopeContext = $this->context->scopeContext();
		$resolver = new ImplicitJoinResolver();
		$query = $resolver->resolve($original, $scopeContext);

		[$builder, $columnMap, $resolved] = $this->buildFromResolved(
			$original,
			$query,
			$resolver,
			$scopeContext,
			$maxRows,
			$outerTables,
			$derived,
		);

		return [$builder, $columnMap, $resolved];
	}

	private function expandStreamableObjects(SelectQuery $original): SelectQuery
	{
		$copy = $original->copy();
		$items = [];
		$changed = false;
		foreach ($copy->getSelections()->getAll() as $item) {
			$expression = $item->getExpression();
			if ($expression instanceof ObjectNode && ! $expression->requiresAssembly()) {
				foreach ($expression->descendants() as $leaf) {
					if ($leaf instanceof FieldNode) {
						$items[] = $item->withExpression(
							SchemaQueryBuilder::schemaFieldRef($copy, $leaf)->as($leaf->getPath()),
						);
					}
				}
				$changed = true;
			} else {
				$items[] = $item;
			}
		}
		if (! $changed) {
			return $original;
		}
		$copy->getSelections()->clear();
		foreach ($items as $item) {
			$copy->getSelections()->addItem($item);
		}

		return $copy;
	}

	/**
	 * @param array<int, string> $outerTables
	 * @return array{
	 *     0: SelectBuilder,
	 *     1: list<array{backend: string, logical: string, field: ?FieldInterface}>,
	 *     2: SelectQuery,
	 *     3: list<DbConditionInterface>,
	 *     4: list<string>,
	 * }
	 */
	private function buildFromResolved(
		SelectQuery $original,
		SelectQuery $query,
		ImplicitJoinResolver $resolver,
		ScopeContext $scopeContext,
		?int $maxRows,
		array $outerTables,
		bool $derived,
	): array {
		$outputNames = $derived ? DerivedOutputColumns::names($original) : [];
		$from = $query->getFrom();
		$sourceTables = $outerTables;
		$derivedColumns = [];
		$reservedAliases = array_fill_keys($outerTables, true);
		foreach ($query->getJoins() as $join) {
			$reservedAliases[$join->getName()] = true;
		}
		if ($from instanceof DerivedSelectQuery) {
			[$inner, $derivedColumns] = $this->statement($from->getInnerQuery(), null, [], derived: true);
			$builder = $inner->asSource($from->getAlias());
			$qualifier = $from->getAlias();
			$sourceTables[spl_object_id($from)] = $qualifier;
		} else {
			// Correlated, including self-referencing, subqueries need their own qualifier.
			$qualifier = self::availableAlias($this->context->aliasFor($original), $reservedAliases);
			$builder = $this->database->table($from->getTable(), $qualifier)->select();
		}
		if (in_array($qualifier, $outerTables, true)) {
			throw UnsupportedQueryException::forReason("Ambiguous subquery qualifier '$qualifier'.");
		}
		$reservedAliases[$qualifier] = true;
		$sourceTables[spl_object_id($query)] = $qualifier;
		$sourceTables[spl_object_id($original)] = $qualifier;

		$explicitAliases = [];
		$pending = array_values($original->getRelationRefs());
		while ($pending !== []) {
			$ref = array_pop($pending);
			array_push($pending, ...array_values($ref->getRelationRefs()));
			if ($ref->hasAliasedPath()) {
				$explicitAliases[$ref->getPathKey()] = true;
			}
		}

		$policyTags = [];
		foreach ($query->getJoins() as $join) {
			if ($join->getConditions() === []) {
				throw UnsupportedQueryException::forQuery($original, sprintf('Join "%s" requires at least one ON condition.', $join->getName()));
			}
			$alias = $join->getName();
			$automatic = ! isset($explicitAliases[$alias])
				&& ($outerTables !== [] || $derived || $join->getPreserveParentScopeCollections() !== []);
			if ($automatic || in_array($alias, $sourceTables, true)) {
				$alias = self::availableAlias($this->context->aliasFor($join), $reservedAliases);
			}
			$reservedAliases[$alias] = true;
			$joinTable = $this->database->table($join->getCollection()->getTable(), $alias);
			$sourceTables[spl_object_id($join)] = $alias;

			$joinType = \strtoupper($join->effectiveType($scopeContext)->name);
			$onConds = [];
			foreach ($join->getConditions() as $cond) {
				$onConds[] = $this->translateCondition($cond, $sourceTables);
			}
			foreach ($scopeContext->activeForSource($join) as $scope) {
				self::collectPolicyTags(TagSet::of($scope->name), $policyTags);
				$onConds[] = $this->context->withinScope(
					$join->getCollection(),
					$scope,
					fn () => $this->translateCondition($scope->condition($join), $sourceTables),
				);
			}

			$on = \count($onConds) === 1 ? $onConds[0] : DbExpr::and(...$onConds);
			$builder->join($joinTable, $on, type: $joinType);
		}

		$selectExprs = [];
		$columnMap = [];
		$usedLogicalNames = [];

		foreach ($query->getSelections()->getAll() as $selectionItem) {
			$selection = $selectionItem->getExpression();
			if ($selection instanceof StarExpression) {
				$source = $selection->getSource();
				$table = $this->qualifier($source, $sourceTables);
				if ($source instanceof DerivedSelectQuery || ($source === $query && $from instanceof DerivedSelectQuery)) {
					foreach ($derivedColumns as $column) {
						$this->registerOutputColumn($column['logical'], $usedLogicalNames);
						$selectExprs[] = (new DbColumnExpr($column['backend'], $table))->as($column['backend']);
						$column['field'] = null;
						$columnMap[] = $column;
					}

					continue;
				}
				// A manual JOIN star contributes no public root fields in ON\Data.
				if ($source instanceof Join && ! $derived) {
					continue;
				}
				$colDef = $this->collectionForSource($source);

				foreach ($colDef->getVisibleFields() as $fieldName) {
					$field = $colDef->getFields()->get($fieldName);
					$logical = $field->getName();
					$backend = $this->registerOutputColumn($logical, $usedLogicalNames);
					$colExpr = new DbColumnExpr($field->getColumn(), $table);
					$selectExprs[] = $colExpr->as($backend);
					$columnMap[] = ['backend' => $backend, 'logical' => $logical, 'field' => $field];
				}

				continue;
			}

			if ($selection instanceof FieldRef || $selection instanceof SourceFieldExpression) {
				$field = $selection->getField();
				$logical = $outputNames[count($columnMap)] ?? ($selection instanceof SourceFieldExpression
					? $selection->getName() : $selection->getSelectionKey());
				$backend = $this->registerOutputColumn($logical, $usedLogicalNames);
				$colExpr = $this->translateExpression($selection, $sourceTables);
				$selectExprs[] = $colExpr->as($backend);
				$columnMap[] = ['backend' => $backend, 'logical' => $logical, 'field' => $field];

				continue;
			}

			if ($selection instanceof AliasedExpression) {
				$inner = $selection->getExpression();
				$logical = $outputNames[count($columnMap)] ?? $selection->getAlias();
				$backend = $this->registerOutputColumn($logical, $usedLogicalNames);
				$dbExpr = $this->translateExpression($inner, $sourceTables);
				$selectExprs[] = new DbAliasedExpr($dbExpr, $backend);
				$columnMap[] = [
					'backend' => $backend,
					'logical' => $logical,
					'field' => self::fieldOf($inner),
				];

				continue;
			}

			if ($outerTables !== [] && $selection instanceof ValueExpressionInterface) {
				// Scalar subqueries can select an unnamed aggregate or literal.
				$alias = '__value_' . count($columnMap);
				$selectExprs[] = $this->translateExpression($selection, $sourceTables);
				$columnMap[] = ['backend' => $alias, 'logical' => $alias, 'field' => self::fieldOf($selection)];

				continue;
			}

			throw UnsupportedQueryException::forQuery(
				$original,
				'unaliased computed, aggregate, and subquery root selections are not supported'
			);
		}

		if ($selectExprs !== []) {
			$builder->select(...$selectExprs);
		} elseif ($derived) {
			throw UnsupportedQueryException::forQuery($original, 'derived queries must select at least one column');
		} else {
			$builder->select(new DbAliasedExpr(DbExpr::literal(1), '__empty'));
		}

		$userConditions = [];
		foreach ($query->getConditionList()->getItems() as $item) {
			$scope = $resolver->scopeOf($item);
			$translate = fn () => $this->translateCondition($item->getCondition(), $sourceTables);
			$condition = $scope === null ? $translate() : $this->context->withinScope(
				$from,
				$scope,
				$translate,
				$scopeContext->usesRootScopesFor($original),
			);
			$tags = $item->getTagSet();
			self::collectPolicyTags($tags, $policyTags);
			if ($scope === null) {
				$userConditions[] = $condition;
			}
			$builder->conditions()->add($condition, $tags, $item->getMeta());
		}

		foreach ($query->getGroups() as $group) {
			$builder->groupBy($this->translateExpression($group, $sourceTables));
		}
		foreach ($query->getHavingConditions() as $having) {
			$builder->having($this->translateCondition($having, $sourceTables));
		}

		foreach ($query->getSorts() as $sort) {
			$builder->orderBy($this->translateSort($sort, $sourceTables));
		}

		$limit = $query->getLimit();
		if ($maxRows !== null) {
			$limit = $limit === null ? $maxRows : min($limit, $maxRows);
		}
		if ($limit !== null) {
			$builder->limit($limit);
		}
		if ($query->getOffset() !== null) {
			$builder->offset($query->getOffset());
		}

		return [$builder, $columnMap, $query, $userConditions, \array_values(array_unique($policyTags))];
	}

	/**
	 * @param array<int, string> $sourceTables
	 */
	private function translateCondition(ConditionInterface $condition, array $sourceTables): DbConditionInterface
	{
		if ($condition instanceof ExistsCondition) {
			[$inner] = $this->statement($condition->getQuery(), null, $sourceTables);

			return new DbExistsCondition($inner, $condition->isNegated());
		}

		if ($condition instanceof ComparisonCondition) {
			$leftField = self::fieldOf($condition->getLeft());
			$rightField = self::fieldOf($condition->getRight());

			$left = $this->translateExpression($condition->getLeft(), $sourceTables, $rightField);
			$right = $this->translateExpression($condition->getRight(), $sourceTables, $leftField);
			$op = match ($condition->getOperator()) {
				ComparisonOperator::EQ => DbComparisonOperator::EQ,
				ComparisonOperator::NEQ => DbComparisonOperator::NEQ,
				ComparisonOperator::GT => DbComparisonOperator::GT,
				ComparisonOperator::GTE => DbComparisonOperator::GTE,
				ComparisonOperator::LT => DbComparisonOperator::LT,
				ComparisonOperator::LTE => DbComparisonOperator::LTE,
				ComparisonOperator::LIKE => DbComparisonOperator::LIKE,
				ComparisonOperator::NOT_LIKE => DbComparisonOperator::NOT_LIKE,
			};

			return new DbComparisonCondition($left, $op, $right);
		}

		if ($condition instanceof NullCondition) {
			return new DbNullCondition(
				$this->translateExpression($condition->getExpression(), $sourceTables),
				negated: $condition->getOperator() === NullOperator::IS_NOT_NULL,
			);
		}

		if ($condition instanceof InCondition) {
			$set = $condition->getSet();
			$targetField = self::fieldOf($condition->getExpression());
			$expr = $this->translateExpression($condition->getExpression(), $sourceTables);
			if ($set instanceof SubqueryExpression) {
				return new DbInCondition($expr, $this->scalarSubquery($set, $sourceTables, 'IN'), $condition->isNegated());
			}
			$values = [];
			foreach ($set as $item) {
				$values[] = $this->translateExpression($item, $sourceTables, $targetField);
			}

			return new DbInCondition($expr, $values, negated: $condition->isNegated());
		}

		if ($condition instanceof LogicalCondition) {
			$dbOp = DbLogicalOperator::from(\strtoupper($condition->getOperator()->value));
			$children = [];
			foreach ($condition->getConditions() as $child) {
				$children[] = $this->translateCondition($child, $sourceTables);
			}

			return new DbLogicalCondition($dbOp, $children);
		}

		if ($condition instanceof NotCondition) {
			return new DbNotCondition($this->translateCondition($condition->getCondition(), $sourceTables));
		}

		throw UnsupportedQueryException::forReason(\sprintf(
			'SelectExecutor does not support condition node "%s".',
			$condition::class,
		));
	}

	/**
	 * @param array<int, string> $sourceTables
	 */
	private function translateExpression(
		ValueExpressionInterface $expression,
		array $sourceTables,
		?FieldInterface $conversionField = null,
	): DbValueExpression {
		if ($expression instanceof FieldRef) {
			return $this->translateFieldRef($expression, $sourceTables);
		}

		if ($expression instanceof SourceFieldExpression) {
			return new DbColumnExpr(
				$expression->getName(),
				$this->qualifier($expression->getSource(), $sourceTables),
			);
		}

		if ($expression instanceof WindowFunctionExpression) {
			$window = $expression->getWindow();

			return new WindowExpr(
				$expression->getFunction()->value,
				array_map(fn ($v) => $this->translateExpression($v, $sourceTables), $window?->getPartitionBy() ?? []),
				array_map(fn ($sort) => $this->translateSort($sort, $sourceTables), $window?->getOrderings() ?? []),
			);
		}

		if ($expression instanceof AggregateExpression) {
			$argument = $expression->getExpression();

			return new FunctionExpr(
				strtoupper($expression->getFunction()->value),
				$argument instanceof StarExpression ? [] : [$this->translateExpression($argument, $sourceTables)],
			);
		}

		if ($expression instanceof ValueOperationExpression) {
			return new FunctionExpr(
				strtoupper($expression->getOperation()->value),
				array_map(fn ($arg) => $this->translateExpression($arg, $sourceTables), $expression->getArguments()),
			);
		}

		if ($expression instanceof SubqueryExpression) {
			return new SubqueryExpr($this->scalarSubquery($expression, $sourceTables));
		}

		if ($expression instanceof FunctionCallExpression) {
			return $this->translateFunction($expression, $sourceTables);
		}

		// Only forward SQL explicitly provided by the application.
		if ($expression instanceof RawSqlExpression) {
			return new RawExpr($expression->getSql(), $expression->getParameters());
		}

		if ($expression instanceof LiteralExpression) {
			$value = $expression->getValue();
			if ($value !== null && $conversionField !== null) {
				$value = $this->gateway->to(
					PhpRepresentation::class,
					$value,
					StorageRepresentation::class,
					LeafNodeResolution::fromField($conversionField),
				);
			}

			return DbExpr::literal($value);
		}

		throw UnsupportedQueryException::forReason(\sprintf(
			'SelectExecutor does not support expression node "%s".',
			$expression::class,
		));
	}

	/**
	 * @param array<int, string> $sourceTables
	 */
	private function translateFunction(FunctionCallExpression $call, array $sourceTables): DbValueExpression
	{
		$class = $call->getFunction();
		if (! is_a($class, QueryFunctionInterface::class, true)) {
			throw InvalidQueryFunctionException::mustImplement($class);
		}
		$function = new $class();
		$args = $call->getArguments();
		if ($function instanceof DateValue || $function instanceof AbstractDatePartFunction) {
			if (count($args) !== 1) {
				throw FunctionArgumentException::arity($class, 1, count($args));
			}
			$name = $function instanceof DateValue ? 'DATE' : strtoupper($function->part()->value);

			return new FunctionExpr($name, [$this->translateExpression($args[0], $sourceTables)]);
		}

		$id = spl_object_id($call);
		if (isset($this->activeFunctions[$id])) {
			throw FunctionCompilationException::recursion($class);
		}
		$this->activeFunctions[$id] = true;

		try {
			$context = new BuilderFunctionContext($this->database, fn ($arg) => $this->translateExpression($arg, $sourceTables));
			$fragment = $function->compile($context, new FunctionArguments($args));

			return new RawExpr($fragment->getSql(), $fragment->getParameters());
		} finally {
			unset($this->activeFunctions[$id]);
		}
	}

	/** @param array<int, string> $sourceTables */
	private function scalarSubquery(SubqueryExpression $expression, array $sourceTables, string $kind = 'scalar'): SelectBuilder
	{
		[$inner, $columns] = $this->statement($expression->getQuery(), null, $sourceTables);
		if (count($columns) !== 1) {
			throw UnsupportedQueryException::forReason("$kind subqueries require exactly one selection");
		}

		return $inner;
	}

	private static function fieldOf(ValueExpressionInterface $value): ?FieldInterface
	{
		return $value instanceof FieldRef || $value instanceof SourceFieldExpression ? $value->getField() : null;
	}

	/** @param array<int, string> $sourceTables */
	private function translateFieldRef(FieldRef $ref, array $sourceTables): DbColumnExpr
	{
		if ($ref->getSourceRelation() !== null) {
			throw UnsupportedQueryException::forReason('An exposed field cannot use the destination table alias.');
		}
		$source = $ref->getSource();
		if (! $source instanceof QuerySourceInterface) {
			throw UnsupportedQueryException::forReason('FieldRef is not bound to a QuerySourceInterface.');
		}

		$qualifier = $this->qualifier($source, $sourceTables);
		$bulkCollection = $this->bulkRootSources[\spl_object_id($source)] ?? null;
		if ($bulkCollection !== null && $this->bulkRootField !== null) {
			return ($this->bulkRootField)($bulkCollection, $ref->getField(), $qualifier);
		}

		return new DbColumnExpr($ref->getField()->getColumn(), $qualifier);
	}

	/**
	 * @param list<string> $policyTags
	 */
	private static function collectPolicyTags(TagSet $tagSet, array &$policyTags): void
	{
		if (! $tagSet->hasTag(ConditionTag::POLICY) && ! $tagSet->hasPrefix(ConditionTag::POLICY)) {
			return;
		}
		foreach ($tagSet->all() as $tag) {
			$single = TagSet::of($tag);
			if ($single->hasTag(ConditionTag::POLICY) || $single->hasPrefix(ConditionTag::POLICY)) {
				$policyTags[] = $tag;
			}
		}
	}

	/**
	 * @param array<int, string> $sourceTables
	 */
	private function translateSort(Sort $sort, array $sourceTables): DbSort
	{
		$dir = DbSortDirection::from(\strtoupper($sort->getDirection()->value));

		return new DbSort($this->translateExpression($sort->getExpression(), $sourceTables), $dir);
	}

	/** @param array<string, true> $reserved */
	private static function availableAlias(string $base, array $reserved): string
	{
		$alias = $base;
		for ($suffix = 1; isset($reserved[$alias]); $suffix++) {
			$alias = $base . '_' . $suffix;
		}

		return $alias;
	}

	/**
	 * @param array<int, string> $sourceTables
	 */
	private function qualifier(QuerySourceInterface $source, array $sourceTables): string
	{
		$oid = \spl_object_id($source);
		if (! isset($sourceTables[$oid])) {
			throw UnsupportedQueryException::forReason(\sprintf(
				'Source "%s" is referenced outside the active query scope.',
				$source::class,
			));
		}

		return $sourceTables[$oid];
	}

	private function collectionForSource(QuerySourceInterface $source): CollectionInterface
	{
		if ($source instanceof SelectQuery && $source->getFrom() instanceof CollectionInterface) {
			return $source->getFrom();
		}
		if ($source instanceof Join) {
			return $source->getCollection();
		}

		throw UnsupportedQueryException::forReason(\sprintf(
			'Unsupported query source "%s" for star expansion.',
			$source::class,
		));
	}

	/**
	 * @param array<string, true> $usedLogicalNames
	 */
	private function registerOutputColumn(string $logical, array &$usedLogicalNames): string
	{
		if (isset($usedLogicalNames[$logical])) {
			throw UnsupportedQueryException::forReason(\sprintf(
				"duplicate root result name '%s' is not supported.",
				$logical,
			));
		}

		$usedLogicalNames[$logical] = true;

		return $logical;
	}
}
