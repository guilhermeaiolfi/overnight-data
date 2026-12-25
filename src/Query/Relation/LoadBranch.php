<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SelectQuery;
use function ON\Data\Record\expandFieldAliases;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;

abstract class LoadBranch
{
	/** @var array<string, mixed> */
	private array $saved = [];

	private ?array $rows = null;
	private bool $reserved = false;
	private ?iterable $batches = null;

	public function save(string $key, mixed $value): void
	{
		$this->saved[$key] = $value;
	}

	public function has(string $key): bool
	{
		return array_key_exists($key, $this->saved);
	}

	public function get(string $key): mixed
	{
		return $this->has($key) ? $this->saved[$key] : throw new LoadRuntimeException("Missing '{$key}' on {$this->label()}.");
	}

	public function setRows(iterable $rows): void
	{
		$this->rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
		$this->batches = null;
	}

	public function getRows(): iterable
	{
		for ($level = $this; $level !== null; $level = $level->parent) {
			if ($level->rows !== null) {
				return $level->rows;
			}
			if ($level->reserved) {
				throw new LoadRuntimeException("Unfinished input for {$level->label()}.");
			}
		}

		throw new LoadRuntimeException("No input for {$this->label()}.");
	}

	public function label(): string
	{
		return $this instanceof Load ? $this->selection->getPathKey() : $this->getCollection()->getName();
	}

	public function reserveRows(): void
	{
		$this->reserved = true;
	}

	/** @param iterable<iterable> $batches */
	public function setBatches(iterable $batches): void
	{
		$this->reserved = true;
		$this->batches = $batches;
	}

	/** @internal */
	public function hasInput(): bool
	{
		return $this->reserved || $this->rows !== null;
	}

	/** @internal */
	public function batches(): iterable
	{
		if ($this->batches === null) {
			if ($this->reserved && $this->rows === null) {
				throw new LoadRuntimeException("Unfinished input for {$this->label()}.");
			}
			yield;

			return;
		}

		$empty = true;
		$batches = $this->batches;
		foreach ($batches as $rows) {
			$empty = false;
			$this->setRows($rows);
			yield;
			$this->rows = null;
			unset($rows);
		}
		if ($empty) {
			$this->setRows([]);
			yield;
		}
	}

	/** @internal */
	public function releaseRows(): void
	{
		$this->rows = $this->batches = null;
	}

	/** @internal */
	public function clearInput(): void
	{
		$this->releaseRows();
		$this->saved = [];
	}

	private ?SelectQuery $query = null;

	private ?QuerySourceInterface $source = null;

	private ?RelationRef $queryLocalRelation = null;

	/**
	 * @var list<Load>
	 */
	private array $children = [];

	/**
	 * @var array<string, true>
	 */
	private array $requiredFieldNames = [];

	private ?RepresentationSchema $representationSchema = null;

	private ?FetchMapping $fetchMapping = null;

	/**
	 * Distinct records loaded for this branch, in first-seen order.
	 *
	 * @var list<ResultRecord>
	 */
	private array $records = [];

	/** @var array<int, ResultRecord> Batch slot to this level's placement. */
	private array $placements = [];

	/** @var array<int, true> */
	private array $storedRecordIds = [];

	protected function __construct(
		public readonly LoadStore $store,
		public readonly ?LoadBranch $parent = null,
	) {
	}

	/**
	 * Lazily built parent lookup indexes: encoded field-list key => [encodedTuple => list<ResultRecord>].
	 *
	 * @var array<string, array<string, list<ResultRecord>>>
	 */
	private array $recordIndexes = [];

	/**
	 * Record count at the time each index in {@see $recordIndexes} was populated.
	 *
	 * @var array<string, int>
	 */
	private array $recordIndexCounts = [];

	/**
	 * Bind this branch's schema node for the current fetch.
	 */
	public function setRepresentationSchema(RepresentationSchema $schema): void
	{
		$this->representationSchema = $schema;
	}

	public function getRepresentationSchema(): RepresentationSchema
	{
		return $this->representationSchema ?? throw LoadRuntimeException::schemaMissing();
	}

	public function setFetchMapping(FetchMapping $fetchMapping): void
	{
		$this->fetchMapping = $fetchMapping;
	}

	public function getFetchMapping(): FetchMapping
	{
		return $this->fetchMapping ?? throw new LogicException('Load branch fetch mapping is not configured.');
	}

	/**
	 * Branch column map: valueKey => SQL alias (`c0`, `c1`, ...).
	 *
	 * @return array<string, string>
	 */
	public function getColumns(): array
	{
		return $this->getFetchMapping()->columnsFor($this);
	}

	/**
	 * Extract this branch's planned column values from a raw SQL row.
	 *
	 * @param array<string, mixed> $sqlRow
	 * @return array<string, mixed>
	 */
	public function extractRow(array $sqlRow): array
	{
		return $this->getFetchMapping()->extractRow($this, $sqlRow);
	}

	public function getRelation(): ?RelationInterface
	{
		return null;
	}

	abstract public function getCollection(): CollectionInterface;

	/**
	 * Projection level this branch writes onto: root {@see SelectQuery} or nested {@see RelationRef}.
	 */
	abstract public function getProjectionLevel(): SelectQuery|RelationRef;

	/**
	 * Record own-level fields required for identity or join correlation.
	 * {@see FetchMapping::planRequiredFields()} allocates SQL columns after schema planning.
	 *
	 * @param list<string> $fieldNames
	 * @return list<string>
	 */
	public function requireFields(array $fieldNames): array
	{
		if ($fieldNames === []) {
			return [];
		}

		$added = [];

		foreach ($fieldNames as $fieldName) {
			$normalized = $this->getCollection()->getField($fieldName)->getName();
			$this->requiredFieldNames[$normalized] = true;
			$added[] = $normalized;
		}

		return $added;
	}

	/**
	 * @return list<string>
	 */
	public function getRequiredFieldNames(): array
	{
		return array_keys($this->requiredFieldNames);
	}

	/**
	 * @return non-empty-list<string>
	 */
	public function requirePrimaryKey(): array
	{
		/** @var non-empty-list<string> */
		return $this->requireFields($this->getCollection()->getPrimaryKey());
	}

	/**
	 * Store the query/source chosen during the initial load-planning stage.
	 */
	public function setQueryContext(
		SelectQuery $query,
		QuerySourceInterface $source,
		?RelationRef $queryLocalRelation,
	): void {
		$this->query = $query;
		$this->source = $source;
		$this->queryLocalRelation = $queryLocalRelation;
	}

	public function hasQuery(): bool
	{
		return $this->query !== null;
	}

	public function getQuery(): SelectQuery
	{
		return $this->query ?? throw new LogicException('Load branch query context is not configured.');
	}

	public function getSource(): QuerySourceInterface
	{
		return $this->source ?? throw new LogicException('Load branch source context is not configured.');
	}

	public function getQueryLocalRelation(): ?RelationRef
	{
		return $this->queryLocalRelation;
	}

	/**
	 * @return list<Load>
	 */
	public function getChildren(): array
	{
		return $this->children;
	}

	/** @return array<string, RelationLoadKnowledge> Includes selected relations with no matching children. */
	public function relationCoverage(ResultRecord $owner): array
	{
		$coverage = [];
		foreach ($this->children as $child) {
			$coverage[$child->selection->getName()] = $child->coverage($owner);
		}

		return $coverage;
	}

	protected function register(ResultRecord $record): ResultRecord
	{
		if ($this->contains($record)) {
			return $record;
		}
		$this->storedRecordIds[spl_object_id($record)] = true;
		$this->records[] = $record;

		return $record;
	}

	public function contains(ResultRecord $record): bool
	{
		return isset($this->storedRecordIds[spl_object_id($record)]);
	}

	/** @param array<string, mixed> $values */
	public function ingestRecord(array $values, ?CollectionInterface $destination = null, ?array $projection = null): ?ResultRecord
	{
		$collection = $destination ?? $this->getCollection();
		$extras = array_intersect_key($values, $this->getFetchMapping()->projectionKeys($this));
		$fields = $extras === [] ? $values : array_diff_key($values, $extras);
		if ($collection->getFieldAliases() !== []) {
			$fields = expandFieldAliases($collection, $fields);
		}
		if ($collection->hasPrimaryKey() && KeyEncoder::extractTuple($collection->getPrimaryKey(), $fields) === null) {
			return null;
		}
		$slot = $this->store->batch->add($collection, $fields);
		if (isset($this->placements[$slot])) {
			if ($extras !== []) {
				$this->placements[$slot]->mergeProjection($extras);
			}

			return $this->placements[$slot];
		}

		$record = $this->placements[$slot] = new ResultRecord($extras, $projection, $this->store->batch, $slot);

		return $this->parent === null ? $this->register($record) : $record;
	}

	protected function owns(ResultRecord $record, CollectionInterface $collection): bool
	{
		return ($this->placements[$record->slot] ?? null) === $record && $this->store->batch->collection($record->slot) === $collection;
	}

	/**
	 * @return list<ResultRecord>
	 */
	public function getRecords(): array
	{
		return $this->records;
	}

	/**
	 * Distinct non-null key tuples across all records currently loaded on this branch.
	 *
	 * @param list<string> $fields
	 * @return list<array<string, scalar>>
	 */
	public function getDistinctKeyValues(array $fields): array
	{
		if ($fields === []) {
			return [];
		}

		$distinct = [];

		foreach ($this->records as $record) {
			$tuple = KeyEncoder::extractTuple($fields, $record->values());

			if ($tuple === null) {
				continue;
			}

			$named = [];

			foreach ($fields as $index => $field) {
				$named[$field] = $tuple[$index];
			}

			$distinct[KeyEncoder::encodeTuple($tuple)] = $named;
		}

		return array_values($distinct);
	}

	/**
	 * Look up loaded records matching a scalar tuple for $fields.
	 *
	 * @param list<string> $fields
	 * @param list<scalar> $values
	 * @return list<ResultRecord>
	 */
	public function findRecordsByKey(array $fields, array $values): array
	{
		$indexKey = implode("\0", $fields);
		$indexedCount = $this->recordIndexCounts[$indexKey] ?? 0;
		$total = count($this->records);

		if ($indexedCount < $total) {
			for ($i = $indexedCount; $i < $total; ++$i) {
				$record = $this->records[$i];
				$tuple = KeyEncoder::extractTuple($fields, $record->values());

				if ($tuple === null) {
					continue;
				}

				$this->recordIndexes[$indexKey][KeyEncoder::encodeTuple($tuple)][] = $record;
			}

			$this->recordIndexCounts[$indexKey] = $total;
		}

		return $this->recordIndexes[$indexKey][KeyEncoder::encodeTuple($values)] ?? [];
	}

	public function child(string $name): Load
	{
		foreach ($this->children as $child) {
			if ($child->selection->getName() === $name) {
				return $child->result;
			}
		}

		throw new LogicException("Unknown child '{$name}'.");
	}

	protected function addChild(Load $child): void
	{
		$this->children[] = $child;
	}
}
