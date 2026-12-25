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

		if (! $this->isMapped($parent)) {
			throw RelationLoaderException::joinedLoadRequiresParentQuery($branch->selection);
		}

		$source = $this->mapping->anchor($parent);
		if ($branch->step > 0) {
			return new RelationRef($source->getQuery(), $branch->getRelation(), $source instanceof RelationRef ? $source : null);
		}

		return $source->relation($branch->getRelation()->getName(), $branch->selection->getAlias());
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
		if ($load->sql !== $this || $source->getQuery() !== $query || $source->getCollection() !== $load->getCollection() || $this->isMapped($load)) {
			throw new RelationLoaderException("Invalid or duplicate SQL source for {$load->label()}.");
		}
		if ($source !== $query && $relation === null) {
			$relation = new RelationRef($query, $load->getRelation());
			$relation->setJoinedSource($source);
		}
		if ($relation !== null && ($relation->getQuery() !== $query || $relation->getJoinedSource() !== $source)) {
			throw new RelationLoaderException("Mismatched SQL relation for {$load->label()}.");
		}
		$this->mapping->bind($load, $relation ?? $query);
		if (! $load->isJoinedAttachment()) {
			$load->reserveRows();
		}
	}

	public function isMapped(LoadBranch $level): bool
	{
		return $this->mapping->isMapped($level);
	}

	public function queryFor(LoadBranch $level): SelectQuery
	{
		return $this->mapping->anchor($level)->getQuery();
	}

	public function sourceFor(LoadBranch $level): QuerySourceInterface
	{
		return $this->mapping->source($level);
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

	/** Extract declared logical fields. Keep expressions local to the projection. */
	public function extract(LoadBranch $load, array $row): ?array
	{
		return $this->mappedRow($load, $row)[0] ?? null;
	}

	/** @return array{array, array}|null */
	private function mappedRow(LoadBranch $load, array $row): ?array
	{
		[$values, $extras] = $this->mapping->splitRow($load, $row);
		$collection = $load->getCollection();
		if ($collection->hasPrimaryKey()) {
			$nulls = 0;
			$key = $collection->getPrimaryKey();
			foreach ($key as $field) {
				if (! array_key_exists($field, $values)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				if ($values[$field] === null) {
					++$nulls;
				}
			}
			if ($nulls === count($key)) {
				return null;
			}
			if ($nulls > 0) {
				throw new RelationLoaderException("Incomplete identity for {$load->label()}.");
			}
		} elseif ($load instanceof Load && $load->isJoinedAttachment() && array_filter($values, static fn ($value) => $value !== null) === []) {
			return null;
		}

		return [$values, $extras];
	}

	/** Receive one mapped SQL row, including expressions and writable flat keys. */
	public function put(Load $load, array $row, ?ResultRecord $owner = null): ?ResultRecord
	{
		$mapped = $this->mappedRow($load, $row);
		if ($mapped === null) {
			return null;
		}
		[$fields, $extras] = $mapped;
		$record = $load->store->put($load, $fields, $owner);
		if ($extras !== []) {
			$record->mergeProjection($extras);
		}
		if ($load->next !== null) {
			$load->captureExpressions($record, $row);
		}
		$this->runtime->observeFlatKeys($load, $row, $record);

		return $record;
	}

	public function selectAuxiliaryColumn(
		Load $branch,
		ValueExpressionInterface $expression,
	): string {
		return $this->mapping->allocateColumn($this->queryFor($branch), $expression);
	}

	public function strategy(Load $branch, LoadStrategy $default = LoadStrategy::SEPARATE_QUERY): LoadStrategy
	{
		$explicit = $branch->step === 0 ? $branch->selection->getStrategy() : null;

		if ($explicit !== null) {
			return $explicit;
		}

		if ($default === LoadStrategy::JOIN && ! $this->isMapped($branch->parent)) {
			return LoadStrategy::SEPARATE_QUERY;
		}

		return $default;
	}
}
