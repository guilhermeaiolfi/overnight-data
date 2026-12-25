<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use LogicException;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Schema\RelationLoadKnowledge;

abstract class AbstractLoader implements SqlLoaderInterface
{
	/**
	 * Max parent-key references per separate-query continuation (Doctrine-style IN batching).
	 */
	protected const SEPARATE_QUERY_BATCH_SIZE = 100;

	protected function assertPathLength(RelationRef $relation, int $expected): void
	{
		$count = count($relation->getRelationPath()->steps);
		if ($count !== $expected) {
			throw new RelationLoaderException("Loader for '{$relation->getName()}' expects {$expected} link(s), got {$count}.");
		}
	}

	/** Additional rule shared by a single-link load, JOIN ON and correlated queries.
	 * @return (Closure(QuerySourceInterface): ConditionInterface)|null
	 */
	protected function relationFilter(): ?Closure
	{
		return null;
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		if (! $this instanceof MatchesByKey && $this->relationFilter() === null) {
			throw new RelationLoaderException("Loader for '{$relation->getName()}' does not support joins.");
		}

		return $this->joinByKeys($relation);
	}

	protected function joinByKeys(RelationRef $relation): QuerySourceInterface
	{
		$this->assertPathLength($relation, 1);
		if ($relation->hasJoinedSource()) {
			return $relation->getJoinedSource();
		}

		$this->assertSupportedRelationConstraints($relation);

		$definition = $relation->getFixedDefinition();
		$source = $relation->getParentSource();

		try {
			$keyPairing = $relation->getRelationPath()->ownerKeyPairing();
		} catch (LogicException) {
			throw RelationLoaderException::relationKeysIncomplete($relation);
		}

		$join = $relation->getQuery()->join(
			$definition->getCollection(),
			$definition->isNullable() ? JoinType::LEFT : JoinType::INNER,
			implode('.', $relation->getPath()),
			$source,
		);
		$join->preserveParentWhenScoped($definition->getCollection());

		RelationKeyQuery::addJoinConditions($keyPairing, $join, $source);
		if (($filter = $this->relationFilter()) !== null) {
			$join->on($filter($join));
		}
		$relation->setJoinedSource($join);

		return $join;
	}

	public function fetch(Load $load): ?Closure
	{
		throw RelationLoaderException::loadingNotImplemented($load->selection);
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as $row) {
			$load->store->putRow($row);
		}
	}

	public function correlate(RelationRef $relation): SelectQuery
	{
		$filter = $this->relationFilter();
		if (! $this instanceof MatchesByKey && $filter === null) {
			throw new RelationLoaderException("Loader for '{$relation->getName()}' does not support correlated queries.");
		}

		$this->assertSupportedRelationConstraints($relation);
		$this->assertPathLength($relation, 1);
		$parentQuery = $relation->getQuery();
		$target = $parentQuery->related($relation->getCollection());

		RelationKeyQuery::correlateRightToLeft(
			$relation->getRelationPath()->ownerKeyPairing(),
			$target,
			$target,
			$relation->getParentRelation() ?? $parentQuery,
		);

		if ($filter !== null) {
			$target->where($filter($target));
		}

		return $target;
	}

	protected function queryRelation(Load $branch): RelationRef
	{
		$parent = $branch->parent;

		if (! $branch->getFetchMapping()->isMapped($parent)) {
			throw RelationLoaderException::joinedLoadRequiresParentQuery($branch->selection);
		}

		$source = $branch->getFetchMapping()->anchor($parent);
		if ($branch !== $branch->first) {
			return new RelationRef($source->getQuery(), $branch->getRelation(), $source instanceof RelationRef ? $source : null);
		}

		return $source->relation($branch->getRelation()->getName(), $branch->selection->getAlias());
	}

	protected function strategy(Load $branch, LoadStrategy $default = LoadStrategy::SEPARATE_QUERY): LoadStrategy
	{
		$explicit = $branch->selectionOptions()?->getStrategy();

		if ($explicit !== null) {
			return $explicit;
		}

		if ($default === LoadStrategy::JOIN && ! $branch->getFetchMapping()->isMapped($branch->parent)) {
			return LoadStrategy::SEPARATE_QUERY;
		}

		return $default;
	}

	/** Start with the current read's executor, services and nested scopes. */
	protected function newQuery(Load $load): SelectQuery
	{
		return $load->selection->getQuery()->related($load->getCollection());
	}

	/** Load a collection using the caller's projection, filters, ordering and per-owner page. */
	protected function fetchMany(Load $load, ?SelectQuery $query = null): Closure
	{
		$relation = $load->selection;
		if ($relation->hasPagination() && $relation->getSorts() === []) {
			throw RelationLoaderException::hasManyLimitOffsetOrderRequired($relation);
		}

		$this->configureSeparateQuery($load, $query);

		return function (Load $load): void {
			$page = $this->prepareCollectionQuery($load, '__ondata_limited_has_many');
			$this->executeSeparateByReferences($load, $page);
		};
	}

	protected function configureSeparateQuery(Load $load, ?SelectQuery $query = null): void
	{
		$query ??= $this->newQuery($load);
		if (($filter = $this->relationFilter()) !== null) {
			$query->where($filter($query));
		}
		$load->bindSource($query);
	}

	/**
	 * @param list<Sort> $sorts
	 * @return list<Sort>
	 */
	protected function withPrimaryKeyOrder(SelectQuery $query, array $sorts): array
	{
		$ordered = [];
		foreach ($sorts as $sort) {
			$expression = $sort->getExpression();
			if ($expression instanceof FieldRef && $expression->getSource() === $query) {
				$ordered[$expression->getName()] = true;
			}
		}

		foreach ($query->getCollection()->getPrimaryKey() as $field) {
			if (! isset($ordered[$field])) {
				$sorts[] = $query->field($field)->asc();
			}
		}

		return $sorts;
	}

	protected function assertSupportedRelationConstraints(RelationRef $relation): void
	{
		$definition = $relation->getDefinition();

		if ($definition->getWhere() !== []) {
			throw RelationLoaderException::relationWhereNotSupported($relation);
		}

		if ($definition->getOrderBy() !== []) {
			throw RelationLoaderException::relationOrderByNotSupported($relation);
		}
	}

	protected function assertNoJoinedSelectionOptions(Load $branch): void
	{
		$relation = $branch->selection;

		if ($relation->getConditions() !== []) {
			throw RelationLoaderException::relationWhereNotSupported($relation);
		}

		if ($relation->getSorts() !== []) {
			throw RelationLoaderException::relationOrderByNotSupported($relation);
		}
	}

	protected function applySeparateQueryConditions(Load $branch): void
	{
		$conditions = $branch->selection->getConditionList();

		if ($conditions->count() === 0) {
			return;
		}

		$query = $branch->getQuery();
		$rebound = $conditions->rebind($branch->getFetchMapping()->sourceMap($branch));
		foreach ($rebound->getItems() as $item) {
			$query->getConditionList()->addItem($item);
		}
	}

	/** @return list<Sort> */
	private function rebindSorts(Load $branch): array
	{
		$relation = $branch->selection;
		$sorts = $relation->getSorts();
		if ($sorts === []) {
			return [];
		}

		$sources = $branch->getFetchMapping()->sourceMap($branch);

		return array_map(static fn (Sort $sort): Sort => $sort->rebind($sources), $sorts);
	}

	protected function applySeparateQueryOptions(Load $branch): void
	{
		$this->applySeparateQueryConditions($branch);
		$sorts = $this->rebindSorts($branch);
		if ($sorts !== []) {
			$branch->getQuery()->orderBy(...$sorts);
		}
	}

	/**
	 * Apply filters and ordering once. For a page, order inside the window instead
	 * and reuse the same window for every batch.
	 */
	protected function prepareCollectionQuery(Load $input, string $alias): ?SelectQuery
	{
		$branch = $input->result;
		$relation = $branch->selection;
		if (! $relation->hasPagination()) {
			$this->applySeparateQueryOptions($branch);

			return null;
		}

		$this->applySeparateQueryConditions($branch);
		$orderBy = $this->withPrimaryKeyOrder($branch->getQuery(), $this->rebindSorts($branch));

		$source = $input->getSource();
		if (! $source instanceof SelectQuery && ! $source instanceof Join) {
			throw new RelationLoaderException("Pagination requires a query or join for {$input->label()}.");
		}
		$partitioned = new PartitionedRelationQuery($source, $input->keys()->getRightFields(), $alias);

		return $partitioned->page($orderBy, $relation->getOffset(), $relation->getLimit());
	}

	/** Reuse the planned statement, replacing only the correlation for each chunk. */
	protected function executeSeparateByReferences(Load $branch, ?SelectQuery $statement = null): void
	{
		$branch->setBatches($this->queryBatches($branch, $statement));
	}

	private function queryBatches(Load $branch, ?SelectQuery $statement): iterable
	{
		$pairing = $branch->keys();
		$references = $branch->parent->getDistinctKeyValues($pairing->getLeftFields());
		$size = max(1, $this->separateQueryBatchSize());
		$source = $branch->getSource();
		$query = $source->getQuery();
		foreach (array_chunk($references, $size) as $chunk) {
			RelationKeyQuery::filterRightByLeftReferences($pairing, $query, $source, $chunk);
			yield ($statement ?? $query)->fetchAll();
		}
	}

	protected function resolveSliceCoverage(Load $branch): RelationLoadKnowledge
	{
		$relation = $branch->selection;

		// A definition filter also narrows the underlying record slice.
		return $this->relationFilter() !== null || $relation->getDefinition()->getWhere() !== [] ? RelationLoadKnowledge::Partial : $relation->getLoadKnowledge();
	}

	protected function separateQueryBatchSize(): int
	{
		return self::SEPARATE_QUERY_BATCH_SIZE;
	}
}
