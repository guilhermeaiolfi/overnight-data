<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationQueryException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\Sort\SortDirection;
use ON\Data\Schema\RelationLoadKnowledge;

final class FirstOfManyLoader extends AbstractLoader
{
	private const DERIVED_ALIAS = '__ondata_first_of_many';

	public function fetch(Load $branch): ?Closure
	{
		$runtime = $branch->sql;
		$branch->setCoverage(RelationLoadKnowledge::Full);
		$relationRef = $branch->selection;
		$strategy = $runtime->strategy($branch);

		if ($strategy === LoadStrategy::JOIN) {
			throw RelationLoaderException::firstOfManyJoinNotSupported($relationRef);
		}

		if ($relationRef->getSorts() !== []) {
			throw RelationLoaderException::firstOfManySelectionOrderByNotSupported($relationRef);
		}

		return $this->configureSeparateQuery($branch, $this->loadData(...));
	}

	private function loadData(Load $branch): void
	{

		$this->applySeparateQueryConditions($branch);
		$pairing = $branch->selection->getRelationPath()->ownerKeyPairing();
		$partitioned = new PartitionedRelationQuery($branch->getQuery(), $pairing->getRightFields(), self::DERIVED_ALIAS);
		$first = $partitioned->first($this->deterministicOrder($branch));
		$this->executeSeparateByReferences(
			$branch,
			$pairing,
			finalize: static fn (): SelectQuery => $first,
		);
	}

	public function join(RelationRef $relation): QuerySourceInterface
	{
		throw RelationLoaderException::firstOfManyJoinNotSupported($relation);
	}

	public function correlate(RelationRef $relation): SelectQuery
	{
		throw RelationQueryException::firstOfManyUnsupported($relation);
	}

	/** @return list<Sort> */
	private function deterministicOrder(Load $branch): array
	{
		$relationRef = $branch->selection;
		$definition = $relationRef->getDefinition();
		$orderBy = $definition->getOrderBy();

		if ($orderBy === []) {
			throw RelationLoaderException::firstOfManyOrderRequired($relationRef);
		}

		$query = $branch->getQuery();
		$sorts = [];

		foreach ($orderBy as $fieldName => $direction) {
			if (is_int($fieldName)) {
				$fieldName = (string) $direction;
				$direction = SortDirection::ASC->value;
			}

			$fieldName = (string) $fieldName;
			$direction = strtolower((string) $direction);
			$sorts[] = $direction === SortDirection::DESC->value
				? $query->field($fieldName)->desc()
				: $query->field($fieldName)->asc();
		}

		return $this->withPrimaryKeyOrder($query, $sorts);
	}
}
