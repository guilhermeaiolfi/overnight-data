<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use LogicException;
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
use ON\Data\Query\SourceMap;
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

	/** Optional single-link SQL rule. A loader chooses explicitly whether to use it in fetch(). */
	protected function query(RelationRef $relation): ?SelectQuery
	{
		return null;
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		$query = $this->membershipQuery($relation, 'joins');
		if ($query !== null && ($query->getJoins() !== [] || $query->getRelationRefs() !== []
			|| $query->getScopeContext()->getExcludedPatterns() !== $relation->getQuery()->getScopeContext()->getExcludedPatterns())) {
			throw new RelationLoaderException("Override join() for '{$relation->getName()}' to handle additional sources or scope exclusions.");
		}

		return $this->joinByKeys($relation, $query);
	}

	protected function joinByKeys(RelationRef $relation, ?SelectQuery $query = null): QuerySourceInterface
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
		if ($query !== null) {
			foreach ($query->getConditionList()->rebind(SourceMap::of($query, $join)) as $item) {
				$join->getConditionList()->addItem($item);
			}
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
			$load->putRow($row);
		}
	}

	public function correlate(RelationRef $relation): SelectQuery
	{
		$query = $this->membershipQuery($relation, 'correlated queries');
		$this->assertSupportedRelationConstraints($relation);
		$this->assertPathLength($relation, 1);
		$parentQuery = $relation->getQuery();
		$target = $query?->copy() ?? $this->newQuery($relation);

		RelationKeyQuery::correlateRightToLeft(
			$relation->getRelationPath()->ownerKeyPairing(),
			$target,
			$target,
			$relation->getParentRelation() ?? $parentQuery,
		);

		return $target;
	}

	private function membershipQuery(RelationRef $relation, string $operation): ?SelectQuery
	{
		$query = $this->query($relation);
		if ($query !== null) {
			$this->assertMembershipQuery($relation, $query);
		} elseif (! $this instanceof MatchesByKeyInterface) {
			throw new RelationLoaderException("Loader for '{$relation->getName()}' does not support {$operation}.");
		}

		return $query;
	}

	private function assertMembershipQuery(Load|RelationRef $target, SelectQuery $query): void
	{
		$relation = $target instanceof Load ? $target->selection : $target;
		$name = $relation->getName();
		if ($query->getFrom() !== $target->getCollection() || $query === $relation->getQuery()
			|| $query->getScopeContext()->getScopes() !== $relation->getQuery()->getScopeContext()->getScopes()) {
			throw new RelationLoaderException("Use newQuery() for the related collection of '{$name}'.");
		}
		if ($query->getLimit() !== null || $query->getOffset() !== null || $query->getSorts() !== []) {
			throw new RelationLoaderException("Set orderBy(), limit() and offset() on relation '{$name}' for per-owner ordering and pagination.");
		}
		if ($query->getGroups() !== [] || $query->getHavingConditions() !== []) {
			throw new RelationLoaderException("Execute a grouped query for '{$name}' directly in a custom loader.");
		}
		$selections = $query->getSelections();
		if (count($selections) !== 1 || ! $selections->hasDefault() || $query->hasSelectedRelations()) {
			throw new RelationLoaderException("Set select() on relation '{$name}' so the loader can plan its projection.");
		}
		if ($this instanceof MatchesByKeyInterface && ($query->getConditions() !== [] || $query->getJoins() !== [])) {
			throw new RelationLoaderException("Remove MatchesByKeyInterface from the filtered loader for '{$name}'.");
		}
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
	protected function newQuery(Load|RelationRef $target): SelectQuery
	{
		$relation = $target instanceof Load ? $target->selection : $target;

		return $relation->getQuery()->related($target->getCollection());
	}

	/** Load a collection using the caller's projection, filters, ordering and per-owner page. */
	protected function fetchMany(Load $load, SelectQuery $query): Closure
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
		if ($query !== null) {
			$this->assertMembershipQuery($load, $query);
		}
		$load->bindSource($query?->copy() ?? $this->newQuery($load));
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
		return ! $this instanceof MatchesByKeyInterface || $relation->getDefinition()->getWhere() !== [] ? RelationLoadKnowledge::Partial : $relation->getLoadKnowledge();
	}

	protected function separateQueryBatchSize(): int
	{
		return self::SEPARATE_QUERY_BATCH_SIZE;
	}
}
