<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SelectQuery;

/** SQL capabilities for one read. Query construction inherits the root's services and scopes. */
final readonly class LoadSql
{
	public function __construct(
		private SelectQuery $rootQuery,
		private QueryExecutorInterface $executor,
		private FetchMapping $mapping,
		private LoadRuntime $runtime,
	) {
	}

	public function getQueryRelation(Load $branch): RelationRef
	{
		$parent = $branch->parent;

		if (! $parent->hasQuery()) {
			throw RelationLoaderException::joinedLoadRequiresParentQuery($branch->selection);
		}

		$source = $parent->getQueryLocalRelation() ?? $parent->getQuery();
		$relation = $branch->selection;

		return $source->relation($relation->getDefinition()->getName(), $relation->getAlias());
	}

	public function query(CollectionInterface $collection): SelectQuery
	{
		return $this->rootQuery->related($collection);
	}

	public function targetQuery(Load $branch, CollectionInterface $target): SelectQuery
	{
		$ref = $branch->selection;
		$node = $branch->parent->getRepresentationSchema()->getDeferredRelation($ref->getName());

		return $this->rootQuery->forRelationTarget($ref, $target, $node->getDeferredPaths());
	}

	/**
	 * Correlate using the destination record, even when the reference uses
	 * a hidden alternate key or the entire public selection is nested.
	 * @param list<string> $fields
	 * @return iterable<array{array<string, mixed>, array<string, mixed>}>
	 */
	public function targetRows(SelectQuery $query, array $fields = []): iterable
	{
		yield from $this->runtime->targetRows($query, $fields);
	}

	public function map(SelectQuery $query, Load $load, ?QuerySourceInterface $source = null, ?RelationRef $relation = null): void
	{
		if ($source !== null && $source !== $query && $relation === null) {
			$relation = new RelationRef($query, $load->getRelation());
			$relation->setJoinedSource($source);
		}
		$load->setQueryContext($query, $source ?? $query, $relation);
		if (! $load->isJoinedAttachment()) {
			$load->reserveRows();
		}
	}

	public function join(Load $load): void
	{
		$ref = $this->getQueryRelation($load);
		$this->map($ref->getQuery(), $load, $ref->getJoinedSource(), $ref);
	}

	public function rows(SelectQuery $query): array
	{
		return $this->executor->fetchAll($query);
	}

	public function extract(LoadBranch $load, array $row): ?array
	{
		$values = $load->extractRow($row);
		foreach ($load->getColumns() as $field => $alias) {
			if (! array_key_exists($alias, $row)) {
				throw LoadRuntimeException::missingRecordField($field);
			}
		}
		if (KeyEncoder::extractTuple($load->getCollection()->getPrimaryKey(), $values) === null) {
			foreach ($load->getCollection()->getPrimaryKey() as $field) {
				if ($values[$field] !== null) {
					throw new RelationLoaderException("Incomplete identity for {$load->label()}.");
				}
			}

			return null;
		}
		$this->runtime->observeFlatKeys($load, $row);

		return $values;
	}

	/**
	 * Bind the query root or a join to its structural role. The reader returns logical fields for this occurrence.
	 *
	 * @return Closure(array<string, mixed>): array<string, mixed>
	 */
	public function mapIntermediate(Load $branch, RelationInterface $role, SelectQuery|Join $source): Closure
	{
		$path = $branch->selection->getRelationPath();
		$step = $path->indexOf($role);
		$link = $path->resolveStep($step);
		if ($source->getCollection() !== $link->target) {
			throw new RelationLoaderException("Source does not match the collection at relation step '{$step}'.");
		}
		$identity = $link->target->hasPrimaryKey() ? $link->target->getPrimaryKey() : [];
		$required = $path->observationFields($step);
		$key = $this->mapping->bindIntermediate($branch, $role, $source, $required);

		return function (array $row) use ($branch, $link, $key, $identity): array {
			$values = $this->mapping->extractRow($branch, $row, $key);
			if ($this->runtime->isObserving() && $identity !== [] && KeyEncoder::extractTuple($identity, $values) !== null) {
				$this->runtime->observeRow($branch, $link->target, $values);
			}

			return $values;
		};
	}

	public function selectAuxiliaryColumn(
		Load $branch,
		ValueExpressionInterface $expression,
	): string {
		return $this->mapping->allocateColumn($branch->getQuery(), $expression);
	}

	public function strategy(Load $branch, LoadStrategy $default = LoadStrategy::SEPARATE_QUERY): LoadStrategy
	{
		$explicit = $branch->selection->getStrategy();

		if ($explicit !== null) {
			return $explicit;
		}

		if ($default === LoadStrategy::JOIN && ! $branch->parent->hasQuery()) {
			return LoadStrategy::SEPARATE_QUERY;
		}

		return $default;
	}
}
