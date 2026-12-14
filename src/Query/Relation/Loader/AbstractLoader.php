<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use LogicException;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\KeyPairCollector;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\SourceMap;

abstract class AbstractLoader implements LoaderInterface
{
	/**
	 * Max parent-key references per separate-query continuation (Doctrine-style IN batching).
	 */
	protected const SEPARATE_QUERY_BATCH_SIZE = 100;

	public function join(RelationRef $relation): QuerySourceInterface
	{
		if ($relation->hasJoinedSource()) {
			return $relation->getJoinedSource();
		}

		$this->assertSupportedRelationConstraints($relation);

		$definition = $relation->getDefinition();
		$source = $relation->getParentSource();

		try {
			$keyPairing = $definition->getKeyPairing();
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
		$relation->setJoinedSource($join);

		return $join;
	}

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		throw RelationLoaderException::loadingNotImplemented($branch->getRelationRef());
	}

	public function correlate(RelationRef $relation): SelectQuery
	{
		$parentQuery = $relation->getQuery();
		$target = $parentQuery->related($relation->getCollection());

		RelationKeyQuery::correlateRightToLeft(
			$relation->getDefinition()->getKeyPairing(),
			$target,
			$target,
			$relation->getParentRelation() ?? $parentQuery,
		);

		return $target;
	}

	/** @param Closure(RelationLoadBranch, LoadRuntime): void $load */
	protected function configureSeparateQuery(RelationLoadBranch $branch, LoadRuntime $runtime, Closure $load): void
	{
		$collection = $branch->getRelationRef()->getCollection();
		$query = $runtime->createQuery($collection);
		$runtime->setQueryContext($branch, $query, $query);
		$this->collectByKeyPairing($branch, $runtime);
		$runtime->continueWith($branch, $load);
	}

	protected function collectByKeyPairing(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$pairing = $relation->getDefinition()->getKeyPairing();
		$runtime->collectWith($branch, new KeyPairCollector($pairing->getLeftFields(), $pairing->getRightFields()));
		$branch->requireFields($relation->getCollection()->getPrimaryKey());
		$branch->requireFields($pairing->getRightFields());
		$branch->getParent()->requireFields($pairing->getLeftFields());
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

	public function getDefaultLoadStrategy(): LoadStrategy
	{
		return LoadStrategy::SEPARATE_QUERY;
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
		$rebound = $conditions->rebind(SourceMap::of($branch->getRelationRef(), $query));
		foreach ($rebound->getItems() as $item) {
			$query->getConditionList()->addItem($item);
		}
	}

	protected function applySeparateQueryOptions(RelationLoadBranch $branch): void
	{
		$query = $branch->getQuery();
		$from = $branch->getRelationRef();

		$this->applySeparateQueryConditions($branch);

		$sorts = $from->getSorts();

		if ($sorts !== []) {
			$query->orderBy(...array_map(
				static fn (Sort $sort): Sort => $sort->rebind(
					SourceMap::of($from, $query),
				),
				$sorts,
			));
		}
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
	): void {
		$references = $branch->getParent()->getDistinctKeyValues($pairing->getLeftFields());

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
	}

	protected function separateQueryBatchSize(): int
	{
		return self::SEPARATE_QUERY_BATCH_SIZE;
	}
}
