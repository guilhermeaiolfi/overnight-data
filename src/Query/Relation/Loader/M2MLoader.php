<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use LogicException;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\JoinType;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\KeyEncoder;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Relation\ResultRecord;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\SourceMap;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Schema\RelationLoadKnowledge;

final class M2MLoader extends AbstractLoader implements RelationNavigatorInterface
{
	private const DERIVED_ALIAS = '__ondata_limited_many_to_many';

	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $index): array
	{
		if (! $relation instanceof M2MRelation || $relation->isDynamic() || $relation->getWhere() !== []
			|| $relation->getOrderBy() !== [] || $relation->getThrough()->getWhere() !== []
			|| $relation->getThrough()->isDynamic()) {
			return ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
		}

		$toPivot = $relation->resolveSchema();
		$toTarget = $relation->getThrough()->resolveSchema();
		if ($toPivot->cardinality !== $relation->getCardinality() || $toPivot->target !== $toTarget->source
			|| ! $toTarget->cardinality->isSingle() || $toTarget->target !== $relation->getCollection()) {
			return ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
		}

		$pivots = $index->follow($owner, $toPivot);
		$coverage = $pivots['coverage'];
		$members = [];
		foreach ($pivots['members'] as $pivot) {
			$result = $index->follow($pivot, $toTarget);
			if ($result['coverage'] !== RelationLoadKnowledge::Full) {
				$coverage = RelationLoadKnowledge::Partial;
			}
			foreach ($result['members'] as $target) {
				$members[spl_object_id($target)] = $target;
			}
		}

		return ['members' => array_values($members), 'coverage' => $coverage];
	}

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$this->assertSupportedRelationConstraints($relation);

		if ($runtime->getLoadStrategy($branch) === LoadStrategy::JOIN) {
			throw RelationLoaderException::joinedLoadingNotImplemented($relation);
		}

		$definition = $this->definition($relation);

		$through = $this->through($relation, $definition);
		$toPivot = $definition->resolveSchema();
		$toTarget = $through->resolveSchema();
		$parentToThrough = $toPivot->keys;
		$throughToTarget = $toTarget->keys;
		$parent = $branch->getParent();

		$query = $runtime->createQuery($toTarget->target);
		$throughSource = $query->join(
			$toPivot->target,
			$definition->isNullable() ? JoinType::LEFT : JoinType::INNER,
			$this->throughJoinName($relation, $query),
		);

		RelationKeyQuery::addJoinConditions($throughToTarget->reverse(), $throughSource, $query);

		$runtime->setQueryContext($branch, $query, $query);

		$throughInnerAliases = [];
		$throughAliasesByField = [];

		foreach ($parentToThrough->getRightFields() as $fieldName) {
			$alias = $runtime->selectAuxiliaryColumn($branch, $throughSource->field($fieldName));
			$throughInnerAliases[] = $alias;
			$throughAliasesByField[$fieldName] = $alias;
		}

		$throughCollection = $toPivot->target;
		$targetCollection = $toTarget->target;
		$observing = $runtime->isObserving();
		$throughColumnMap = [];
		$throughRequiredFields = [];

		if ($observing) {
			$throughPkFields = $throughCollection->hasPrimaryKey() ? $throughCollection->getPrimaryKey() : [];
			$throughRequiredFields = $throughPkFields !== [] ? $throughPkFields : $parentToThrough->getRightFields();
			$throughObservedFields = array_values(array_unique([
				...$throughPkFields,
				...$parentToThrough->getRightFields(),
				...$throughToTarget->getLeftFields(),
			]));

			foreach ($throughObservedFields as $fieldName) {
				if (! isset($throughAliasesByField[$fieldName])) {
					$throughAliasesByField[$fieldName] = $runtime->selectAuxiliaryColumn($branch, $throughSource->field($fieldName));
				}
				$throughColumnMap[$fieldName] = [
					'alias' => $throughAliasesByField[$fieldName],
					'column' => $throughCollection->getField($fieldName)->getColumn(),
				];
			}

			$branch->requireFields($throughToTarget->getRightFields());
		}

		$parentFields = $parentToThrough->getLeftFields();
		$runtime->collectWith(
			$branch,
			function (RelationLoadBranch $branch, array $row) use (
				$runtime,
				$parentFields,
				$throughInnerAliases,
				$observing,
				$throughCollection,
				$throughColumnMap,
				$throughRequiredFields,
			): ?ResultRecord {
				if ($observing) {
					$pivotRow = self::observedPivotRow($row, $throughColumnMap, $throughRequiredFields);
					if ($pivotRow !== null) {
						$runtime->observeRow($branch, $throughCollection, $pivotRow);
					}
				}

				$record = $branch->ingestRecord($branch->extractRow($row));

				if ($record === null) {
					return null;
				}

				$throughTuple = KeyEncoder::extractTuple($throughInnerAliases, $row);

				if ($throughTuple === null) {
					return $record;
				}

				$parent = $branch->getParent();

				foreach ($parent->findRecordsByKey($parentFields, $throughTuple) as $parentRecord) {
					$parent->attachChild($parentRecord, $branch, $record);
				}

				return $record;
			},
		);
		$branch->requireFields($targetCollection->getPrimaryKey());
		$parent->requireFields($parentFields);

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
					observeSliceCollection: $throughCollection,
				);

				return;
			}

			$this->applySeparateQueryConditions($branch);
			$sources = SourceMap::of($relationRef, $branch->getQuery());
			$sorts = array_map(static fn (Sort $sort): Sort => $sort->rebind($sources), $relationRef->getSorts());
			$orderBy = $this->withPrimaryKeyOrder($branch->getQuery(), $sorts);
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
				)->page($relationRef->getOffset(), $relationRef->getLimit()),
				observeSliceCollection: $throughCollection,
			);
		});
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		$this->assertSupportedRelationConstraints($relation);

		$definition = $this->definition($relation);

		$through = $this->through($relation, $definition);
		$toPivot = $definition->resolveSchema();
		$toTarget = $through->resolveSchema();

		$source = $relation->getParentSource();
		$type = $definition->isNullable() ? JoinType::LEFT : JoinType::INNER;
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
		$definition = $this->definition($relation);
		$through = $this->through($relation, $definition);
		$toPivot = $definition->resolveSchema();
		$toTarget = $through->resolveSchema();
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

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, array{alias: string, column: string}> $columns
	 * @param list<string> $identityFields
	 * @return array<string, mixed>|null
	 */
	private static function observedPivotRow(array $row, array $columns, array $identityFields): ?array
	{
		foreach ($identityFields as $field) {
			if (($row[$columns[$field]['alias']] ?? null) === null) {
				return null;
			}
		}

		$pivot = [];
		foreach ($columns as ['alias' => $alias, 'column' => $column]) {
			if (array_key_exists($alias, $row)) {
				$pivot[$column] = $row[$alias];
			}
		}

		return $pivot;
	}

	private function through(RelationRef $relation, M2MRelation $definition): M2MThrough
	{
		try {
			$through = $definition->getThrough();
		} catch (LogicException) {
			throw RelationLoaderException::missingThrough($relation);
		}
		if ($through->getWhere() !== []) {
			throw RelationLoaderException::throughWhereNotSupported($relation);
		}

		return $through;
	}

	private function definition(RelationRef $relation): M2MRelation
	{
		$definition = $relation->getDefinition();
		if (! $definition instanceof M2MRelation) {
			throw RelationLoaderException::malformedThrough($relation, 'does not use an M2M relation definition.');
		}

		return $definition;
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
