<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\ValueExpressionInterface;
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

		return $source->relation($branch->getRelation()->getName(), $branch->step === 0 ? $branch->selection->getAlias() : null);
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
		$source ??= $query;
		if ($load->sql !== $this || $source->getQuery() !== $query || $source->getCollection() !== $load->getCollection() || $load->hasQuery()) {
			throw new RelationLoaderException("Invalid or duplicate SQL source for {$load->label()}.");
		}
		if ($source !== $query && $relation === null) {
			$relation = new RelationRef($query, $load->getRelation());
			$relation->setJoinedSource($source);
		}
		$load->setQueryContext($query, $source, $relation);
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
		if ($load->getCollection()->hasPrimaryKey() && KeyEncoder::extractTuple($load->getCollection()->getPrimaryKey(), $values) === null) {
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
