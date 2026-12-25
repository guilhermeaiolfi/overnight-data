<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use LogicException;
use ON\Data\Definition\Relation\M2MRelation;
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

final class M2MLoader extends AbstractLoader implements RelationNavigatorInterface
{
	use NavigatesRelationOrigin;
	private const DERIVED_ALIAS = '__ondata_limited_many_to_many';

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$relation = $branch->getRelationRef();
		$this->assertSupportedRelationConstraints($relation);

		if ($runtime->getLoadStrategy($branch) === LoadStrategy::JOIN) {
			throw RelationLoaderException::joinedLoadingNotImplemented($relation);
		}

		$definition = $this->definition($relation);

		$this->assertThrough($relation, $definition);
		[$toPivot, $toTarget] = $relation->getOrigin()->fixedLinks();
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

		$ownerAliases = [];

		foreach ($parentToThrough->getRightFields() as $fieldName) {
			$ownerAliases[$fieldName] = $runtime->selectAuxiliaryColumn($branch, $throughSource->field($fieldName));
		}

		$throughCollection = $toPivot->target;
		$targetCollection = $toTarget->target;
		$membership = $branch->sourceAt(0);
		$throughInnerAliases = array_values($ownerAliases);
		$throughAliasesByField = [];
		$throughRequiredFields = [];

		if ($runtime->isObserving() || $membership !== null) {
			$throughPkFields = $throughCollection->hasPrimaryKey() ? $throughCollection->getPrimaryKey() : [];
			$throughRequiredFields = $throughPkFields !== [] ? $throughPkFields : $parentToThrough->getRightFields();
			$throughObservedFields = $relation->getOrigin()->observationFields(0);
			foreach ($membership?->getFields() ?? [] as $field) {
				$throughObservedFields[] = $field->getFieldName();
			}

			foreach (array_unique($throughObservedFields) as $fieldName) {
				$throughAliasesByField[$fieldName] = $ownerAliases[$fieldName] ?? $runtime->selectAuxiliaryColumn($branch, $throughSource->field($fieldName));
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
				$membership,
				$throughCollection,
				$throughAliasesByField,
				$throughRequiredFields,
			): ?ResultRecord {
				$pivotRow = null;
				if ($throughAliasesByField !== []) {
					$pivotRow = self::observedPivotRow($row, $throughAliasesByField, $throughRequiredFields);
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
				if ($membership !== null && $pivotRow === null) {
					throw new RelationLoaderException('Cannot project a membership without its identity.');
				}
				$item = $membership === null ? $record : ResultOccurrence::fromSource($record, $membership, $pivotRow);

				foreach ($parent->findRecordsByKey($parentFields, $throughTuple) as $parentRecord) {
					$parent->attachChild($parentRecord, $branch, $item);
				}

				return $record;
			},
		);
		$branch->requireFields($targetCollection->getPrimaryKey());
		$parent->requireFields($parentFields);

		$runtime->observeKeys($branch, $parentFields, $throughToTarget->getRightFields());

		$runtime->continueWith($branch, function (RelationLoadBranch $branch, LoadRuntime $runtime) use ($throughSource, $throughCollection, $parentToThrough, $membership): void {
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
			$occurrenceKeys = [];
			if ($membership !== null) {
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
				observeSliceCollection: $throughCollection,
			);
		});
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		$this->assertSupportedRelationConstraints($relation);

		$definition = $this->definition($relation);

		$this->assertThrough($relation, $definition);
		[$toPivot, $toTarget] = $relation->getOrigin()->fixedLinks();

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
		$this->assertThrough($relation, $definition);
		[$toPivot, $toTarget] = $relation->getOrigin()->fixedLinks();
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
	 * @param array<string, string> $aliasesByField
	 * @param list<string> $identityFields
	 * @return array<string, mixed>|null
	 */
	private static function observedPivotRow(array $row, array $aliasesByField, array $identityFields): ?array
	{
		foreach ($identityFields as $field) {
			if (($row[$aliasesByField[$field]] ?? null) === null) {
				return null;
			}
		}

		$pivot = [];
		foreach ($aliasesByField as $field => $alias) {
			if (array_key_exists($alias, $row)) {
				$pivot[$field] = $row[$alias];
			}
		}

		return $pivot;
	}

	private function assertThrough(RelationRef $relation, M2MRelation $definition): void
	{
		try {
			$through = $definition->getThrough();
		} catch (LogicException) {
			throw RelationLoaderException::missingThrough($relation);
		}
		$this->assertOriginLength($relation, 2);
		if ($through->getWhere() !== []) {
			throw RelationLoaderException::throughWhereNotSupported($relation);
		}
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
