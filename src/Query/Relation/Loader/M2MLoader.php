<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Join;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;

final class M2MLoader extends AbstractLoader implements MatchesByKeyInterface
{
	private const DERIVED_ALIAS = '__ondata_limited_many_to_many';

	public function fetch(Load $load): ?Closure
	{
		$relation = $load->getSelection();
		$this->assertSupportedRelationConstraints($relation);

		if ($this->resolveStrategy($load) === LoadStrategy::JOIN) {
			throw RelationLoaderException::joinedLoadingNotImplemented($relation);
		}

		[$toPivot, $toTarget] = $this->pivotPath($relation);
		$query = $relation->getQuery()->related($toTarget->target);
		$itemJoin = $this->joinThrough($relation, $query, $toTarget);
		// The item comes from the join, the destination from the query itself.
		$load->bindSource($itemJoin);
		$load->getResult()->bindSource($query);

		if ($toPivot->target->hasPrimaryKey()) {
			$load->observeSlices($this->resolveSliceCoverage($load));
		}

		return function (Load $load): void {
			$page = $this->prepareCollectionQuery($load, self::DERIVED_ALIAS);
			$this->executeSeparateByReferences($load, $page);
		};
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		$this->assertSupportedRelationConstraints($relation);

		[$toPivot, $toTarget] = $this->pivotPath($relation);

		$source = $relation->getParentSource();
		$type = $relation->getDefinition()->isNullable() ? JoinType::LEFT : JoinType::INNER;
		$query = $relation->getQuery();

		$throughSource = $query->join(
			$toPivot->target,
			$type,
			$this->throughJoinName($relation, $query),
			$source,
		);
		$relation->bindJoinedStep($relation->getDefinition(), $throughSource);
		$throughSource->preserveParentWhenScoped($toPivot->target, $toTarget->target);

		RelationKeyQuery::addJoinConditions($toPivot->keys, $throughSource, $source);
		// A LEFT JOIN to an invisible target would still expose the item's fields.
		// Match the item only when its destination participates in this read.
		if ($throughSource->effectiveType($query->getScopeContext()) === JoinType::LEFT) {
			$visible = $query->related($toTarget->target)->select(...$toTarget->keys->getRightFields());
			RelationKeyQuery::correlateRightToLeft($toTarget->keys, $visible, $visible, $throughSource);
			$throughSource->on(x()->exists($visible));
		}

		$target = $query->join(
			$toTarget->target,
			$type,
			implode('.', $relation->getPath()),
			$throughSource,
		);
		$target->preserveParentWhenScoped($toPivot->target, $toTarget->target);

		RelationKeyQuery::addJoinConditions($toTarget->keys, $target, $throughSource);

		return $target;
	}

	public function correlate(RelationRef $relation): SelectQuery
	{
		[$toPivot, $toTarget] = $this->pivotPath($relation);
		$parentQuery = $relation->getQuery();
		$target = $parentQuery->related($toTarget->target);
		$leftSource = $relation->getParentRelation() ?? $parentQuery;

		$throughSource = $this->joinThrough($relation, $target, $toTarget);

		RelationKeyQuery::correlateRightToLeft(
			$toPivot->keys,
			$target,
			$throughSource,
			$leftSource,
		);

		return $target;
	}

	/** Target-rooted queries require a matching link to the owner, even for a nullable relation. */
	private function joinThrough(RelationRef $relation, SelectQuery $target, RelationSchema $toTarget): Join
	{
		$through = $target->join($toTarget->source, JoinType::INNER, $this->throughJoinName($relation, $target));
		RelationKeyQuery::addJoinConditions($toTarget->keys->reverse(), $through, $target);

		return $through;
	}

	/** @return array{RelationSchema, RelationSchema} Owner to pivot, then pivot to target. */
	private function pivotPath(RelationRef $relation): array
	{
		$definition = $relation->getDefinition();
		if (! $definition instanceof M2MRelation) {
			throw RelationLoaderException::malformedThrough($relation, 'does not use an M2M relation definition.');
		}
		if (! $definition->hasThrough()) {
			throw RelationLoaderException::missingThrough($relation);
		}
		$this->assertPathLength($relation, 2);
		if ($definition->hasResultFilter()) {
			throw RelationLoaderException::throughWhereNotSupported($relation);
		}

		$path = $relation->getRelationPath();

		return array_map($path->resolveStep(...), array_keys($path->steps));
	}

	private function throughJoinName(RelationRef $relation, SelectQuery $query): string
	{
		$base = implode('.', $relation->getPath()) . '@through';
		$used = [];
		foreach ($query->getJoins() as $join) {
			$used[$join->getName()] = true;
		}

		$name = $base;
		for ($suffix = 2; isset($used[$name]); ++$suffix) {
			$name = $base . '_' . $suffix;
		}

		return $name;
	}
}
