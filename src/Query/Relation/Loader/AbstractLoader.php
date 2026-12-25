<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\KeyPairCollector;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationLoadBranch;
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
		if (! static::FOLLOWS_KEYS && $this->relationFilter() === null) {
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

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		throw RelationLoaderException::loadingNotImplemented($branch->getRelationRef());
	}

	public function correlate(RelationRef $relation): SelectQuery
	{
		$filter = $this->relationFilter();
		if (! static::FOLLOWS_KEYS && $filter === null) {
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

	/** @param Closure(RelationLoadBranch, LoadRuntime): void $load */
	protected function configureSeparateQuery(RelationLoadBranch $branch, LoadRuntime $runtime, Closure $load): void
	{
		$this->assertPathLength($branch->getRelationRef(), 1);
		$collection = $branch->getRelationRef()->getCollection();
		$query = $runtime->createQuery($collection);
		if (($filter = $this->relationFilter()) !== null) {
			$query->where($filter($query));
		}
		$runtime->setQueryContext($branch, $query, $query);
		$this->collectByKeyPairing($branch, $runtime);
		$runtime->continueWith($branch, $load);
	}

	protected function collectByKeyPairing(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$pairing = $relation->getRelationPath()->ownerKeyPairing();
		$leftFields = $pairing->getLeftFields();
		$rightFields = $pairing->getRightFields();
		$runtime->collectWith($branch, new KeyPairCollector($leftFields, $rightFields));
		// Non-structural extensions can still supply a key pairing directly.
		if (! $relation->getDefinition() instanceof RelationSchemaResolverInterface) {
			$branch->requirePrimaryKey();
			$branch->requireFields($rightFields);
			$branch->getParent()->requireFields($leftFields);
		}
		$runtime->observeKeys($branch, $leftFields, $rightFields);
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

	protected function assertNoJoinedSelectionOptions(RelationLoadBranch $branch): void
	{
		$relation = $branch->getRelationRef();

		if ($relation->getConditions() !== []) {
			throw RelationLoaderException::relationWhereNotSupported($relation);
		}

		if ($relation->getSorts() !== []) {
			throw RelationLoaderException::relationOrderByNotSupported($relation);
		}
	}

	protected function applySeparateQueryConditions(RelationLoadBranch $branch): void
	{
		$conditions = $branch->getRelationRef()->getConditionList();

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
	private function rebindSorts(RelationLoadBranch $branch): array
	{
		$relation = $branch->getRelationRef();
		$sorts = $relation->getSorts();
		if ($sorts === []) {
			return [];
		}

		$sources = $branch->getFetchMapping()->sourceMap($branch);

		return array_map(static fn (Sort $sort): Sort => $sort->rebind($sources), $sorts);
	}

	protected function applySeparateQueryOptions(RelationLoadBranch $branch): void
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
	 *
	 * @return (Closure(SelectQuery): SelectQuery)|null
	 */
	protected function prepareCollectionQuery(
		RelationLoadBranch $branch,
		RelationKeyPairing $pairing,
		string $alias,
		?Join $correlationSource = null,
	): ?Closure {
		$relation = $branch->getRelationRef();
		if (! $relation->hasPagination()) {
			$this->applySeparateQueryOptions($branch);

			return null;
		}

		$this->applySeparateQueryConditions($branch);
		$orderBy = $this->withPrimaryKeyOrder($branch->getQuery(), $this->rebindSorts($branch));

		$partitioned = new PartitionedRelationQuery($correlationSource ?? $branch->getQuery(), $pairing->getRightFields(), $alias);
		$page = $partitioned->page($orderBy, $relation->getOffset(), $relation->getLimit());

		return static fn (): SelectQuery => $page;
	}

	/**
	 * Run separate queries in parent-key chunks (default 100).
	 *
	 * Callers should apply template options (where/orderBy) on {@see RelationLoadBranch::getQuery()}
	 * before calling. Each chunk replaces {@see ConditionTag::CORRELATION} on the condition list.
	 *
	 * @param (callable(SelectQuery): QuerySourceInterface)|null $rightSource
	 *        Resolves the correlated source (defaults to the branch query itself).
	 * @param (callable(SelectQuery): SelectQuery)|null $finalize
	 *        Optional transform after correlation (e.g. windowed HasMany / FirstOfMany wrappers).
	 */
	protected function executeSeparateByReferences(
		RelationLoadBranch $branch,
		LoadRuntime $runtime,
		RelationKeyPairing $pairing,
		?callable $rightSource = null,
		?callable $finalize = null,
		?CollectionInterface $observeSliceCollection = null,
	): void {
		$leftFields = $pairing->getLeftFields();
		$references = $branch->getParent()->getDistinctKeyValues($leftFields);

		if ($references === []) {
			return;
		}

		$query = $branch->getQuery();
		$batchSize = max(1, $this->separateQueryBatchSize());

		foreach (array_chunk($references, $batchSize) as $chunk) {
			$source = $rightSource !== null ? $rightSource($query) : $query;
			RelationKeyQuery::filterRightByLeftReferences($pairing, $query, $source, $chunk);
			$runtime->execute($branch, $finalize !== null ? $finalize($query) : $query);
		}

		if ($observeSliceCollection !== null && $runtime->isObserving()) {
			$this->observeSlicesByReferences($branch, $runtime, $pairing, $observeSliceCollection, $references);
		}
	}

	/** @param list<array<string, scalar>> $references */
	protected function observeSlicesByReferences(
		RelationLoadBranch $branch,
		LoadRuntime $runtime,
		RelationKeyPairing $pairing,
		CollectionInterface $collection,
		array $references,
	): void {
		$rightFields = $pairing->getRightFields();
		$leftFields = $pairing->getLeftFields();
		$coverage = $this->resolveSliceCoverage($branch);
		foreach ($references as $reference) {
			$values = array_map(static fn (string $field) => $reference[$field], $leftFields);
			$runtime->observeSlice($branch, $collection, $rightFields, $values, $coverage);
		}
	}

	protected function resolveSliceCoverage(RelationLoadBranch $branch): RelationLoadKnowledge
	{
		$relation = $branch->getRelationRef();

		// A definition filter also narrows the underlying record slice.
		return $this->relationFilter() !== null || $relation->getDefinition()->getWhere() !== [] ? RelationLoadKnowledge::Partial : $relation->getLoadKnowledge();
	}

	protected function separateQueryBatchSize(): int
	{
		return self::SEPARATE_QUERY_BATCH_SIZE;
	}
}
