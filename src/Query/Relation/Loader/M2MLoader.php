<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\KeyEncoder;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Relation\ResultOccurrence;
use ON\Data\Query\Relation\ResultRecord;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\SourceMap;

final class M2MLoader extends AbstractLoader
{
	private const DERIVED_ALIAS = '__ondata_limited_many_to_many';

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$this->assertSupportedRelationConstraints($relation);

		if ($runtime->getLoadStrategy($branch) === LoadStrategy::JOIN) {
			throw RelationLoaderException::joinedLoadingNotImplemented($relation);
		}

		[$toPivot, $toTarget] = $this->pivotPath($relation);
		$parentToThrough = $toPivot->keys;
		$throughToTarget = $toTarget->keys;

		$query = $runtime->createQuery($toTarget->target);
		$throughSource = $query->join(
			$toPivot->target,
			$relation->getDefinition()->isNullable() ? JoinType::LEFT : JoinType::INNER,
			$this->throughJoinName($relation, $query),
		);

		RelationKeyQuery::addJoinConditions($throughToTarget->reverse(), $throughSource, $query);

		$runtime->setQueryContext($branch, $query, $query);

		$readItem = $runtime->mapIntermediate($branch, $relation->getDefinition(), $throughSource);
		$throughCollection = $toPivot->target;
		$itemSource = $throughCollection->hasPrimaryKey()
			? $branch->sourceAt($relation->getDefinition()) ?? throw new RelationLoaderException("Missing item identity for '{$relation->getName()}'.")
			: null;
		$parentFields = $parentToThrough->getLeftFields();
		$ownerFields = $parentToThrough->getRightFields();
		$runtime->collectWith(
			$branch,
			static function (RelationLoadBranch $branch, array $row) use ($readItem, $itemSource, $parentFields, $ownerFields): ?ResultRecord {
				$pivot = $readItem($row);
				$record = $branch->ingestRecord($branch->extractRow($row));
				if ($record === null) {
					return null;
				}

				$tuple = KeyEncoder::extractTuple($ownerFields, $pivot);
				if ($tuple === null) {
					return $record;
				}

				$item = $itemSource === null ? $record : ResultOccurrence::fromSource($record, $itemSource, $pivot);
				foreach ($branch->getParent()->findRecordsByKey($parentFields, $tuple) as $owner) {
					$branch->getParent()->attachChild($owner, $branch, $item);
				}

				return $record;
			},
		);

		$runtime->observeKeys($branch, $parentFields, $throughToTarget->getRightFields());

		$runtime->continueWith($branch, function (RelationLoadBranch $branch, LoadRuntime $runtime) use ($throughSource, $throughCollection, $parentToThrough): void {
			$relationRef = $branch->getRelationRef();
			$rightSource = static fn () => $throughSource;
			if ($relationRef->getLimit() === null && ! $relationRef->hasOffset()) {
				$this->applySeparateQueryOptions($branch);
				$this->executeSeparateByReferences(
					$branch,
					$runtime,
					$parentToThrough,
					rightSource: $rightSource,
					observeSliceCollection: $throughCollection->hasPrimaryKey() ? $throughCollection : null,
				);

				return;
			}

			$this->applySeparateQueryConditions($branch);
			$sources = SourceMap::of($relationRef, $branch->getQuery());
			$sorts = array_map(static fn (Sort $sort): Sort => $sort->rebind($sources), $relationRef->getSorts());
			$orderBy = $this->withPrimaryKeyOrder($branch->getQuery(), $sorts);
			$occurrenceKeys = [];
			if ($throughCollection->hasPrimaryKey()) {
				foreach (array_diff($throughCollection->getPrimaryKey(), $parentToThrough->getRightFields()) as $key) {
					$occurrenceKeys[] = $throughSource->field($key);
					$orderBy[] = $throughSource->field($key)->asc();
				}
			}
			$this->executeSeparateByReferences(
				$branch,
				$runtime,
				$parentToThrough,
				rightSource: $rightSource,
				finalize: static fn (SelectQuery $query): SelectQuery => PartitionedRelationQuery::wrap(
					$query,
					$parentToThrough->getRightFields(),
					$orderBy,
					self::DERIVED_ALIAS,
					through: $throughSource,
					occurrenceKeys: $occurrenceKeys,
				)->page($relationRef->getOffset(), $relationRef->getLimit()),
				observeSliceCollection: $throughCollection->hasPrimaryKey() ? $throughCollection : null,
			);
		});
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
		$throughSource->preserveParentWhenScoped($toPivot->target, $toTarget->target);

		RelationKeyQuery::addJoinConditions($toPivot->keys, $throughSource, $source);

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

		$throughSource = $target->join(
			$toPivot->target,
			JoinType::INNER,
			implode('.', $relation->getPath()) . '@through',
		);

		RelationKeyQuery::addJoinConditions(
			$toTarget->keys->reverse(),
			$throughSource,
			$target,
		);

		RelationKeyQuery::correlateRightToLeft(
			$toPivot->keys,
			$target,
			$throughSource,
			$leftSource,
		);

		return $target;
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
