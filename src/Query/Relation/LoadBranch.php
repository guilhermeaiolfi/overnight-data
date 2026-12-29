<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\ValueComparison;
use RuntimeException;
use WeakMap;

/** @internal Runtime execution node for one root or relation load level. */
abstract class LoadBranch
{
	/** @var array<string, mixed> */
	private array $saved = [];

	private ?array $rows = null;
	protected bool $expectsRows = false;
	protected ?iterable $batches = null;

	private ?LoadParent $parentView = null;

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
		return $this->has($key) ? $this->saved[$key] : throw new LoadRuntimeException("Missing '{$key}' on {$this->getLabel()}.");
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
			if ($level->hasOwnInput()) {
				throw new LoadRuntimeException("Unfinished input for {$level->getLabel()}.");
			}
		}

		throw new LoadRuntimeException("No input for {$this->getLabel()}.");
	}

	abstract public function getLabel(): string;

	/** @param iterable<iterable> $batches */
	public function setBatches(iterable $batches): void
	{
		$this->rows = null;
		$this->batches = $batches;
	}

	public function hasOwnInput(): bool
	{
		return $this->expectsRows || $this->hasSuppliedRows();
	}

	public function hasSuppliedRows(): bool
	{
		return $this->rows !== null || $this->batches !== null;
	}

	public function iterateBatches(): iterable
	{
		if ($this->batches === null) {
			if ($this->expectsRows && $this->rows === null) {
				throw new LoadRuntimeException("Unfinished input for {$this->getLabel()}.");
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

	public function releaseRows(): void
	{
		$this->rows = $this->batches = null;
		$this->expectsRows = false;
	}

	public function clearInput(): void
	{
		$this->releaseRows();
		$this->saved = [];
	}

	/**
	 * @var list<RelationLoadBranch>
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
	 * @var list<Record>
	 */
	private array $records = [];

	/** @var array<int, true> Records ingested by this branch. */
	private array $placements = [];

	/** @var array<int, true> */
	private array $storedRecordIds = [];

	private readonly ?Registry $managedRegistry;

	/** @var WeakMap<Record, array<string, mixed>>|null */
	private ?WeakMap $extras = null;

	/** @var WeakMap<Record, array<string, mixed>>|null */
	private ?WeakMap $expressions = null;

	/** @var WeakMap<Record, array<string, mixed>>|null */
	private ?WeakMap $projections = null;

	public function setExtras(Record $record, array $extras): void
	{
		if ($extras === []) {
			unset($this->extras[$record]);

			return;
		}
		$this->extras ??= new WeakMap();
		$this->extras[$record] = $extras;
	}

	/** @return array<string, mixed>|null */
	public function getDeferredProjection(Record $record): ?array
	{
		return $this->projections[$record] ?? null;
	}

	/** @return array<string, mixed> */
	protected function getExpressions(Record $record): array
	{
		return $this->expressions[$record] ?? [];
	}

	/** Release weak keys and scratch state even if a loader keeps the branch graph alive. */
	public function releaseSelections(): void
	{
		$this->extras = $this->expressions = $this->projections = null;
		$this->parentView = null;
		foreach ($this->children as $child) {
			$child->releaseSelections();
		}
	}

	public function isManaged(): bool
	{
		return $this->managedRegistry !== null;
	}

	private readonly ?LoadBranch $parent;
	private readonly RecordStore $store;

	protected function __construct(
		?LoadBranch $parent = null,
		?RecordStore $store = null,
	) {
		$this->parent = $parent;
		$this->store = $store ?? $parent?->store ?? new RecordStore();
		$this->managedRegistry = $store !== null ? $this->getCollection()->getRegistry() : $parent?->managedRegistry;
	}

	public function getParent(): ?LoadBranch
	{
		return $this->parent;
	}

	public function getStore(): RecordStore
	{
		return $this->store;
	}

	public function asParent(): LoadParent
	{
		return $this->parentView ??= new LoadParent($this);
	}

	private array $recordIndexes = [];

	/**
	 * Record count at the time each index in {@see $recordIndexes} was populated.
	 *
	 * @var array<string, int>
	 */
	private array $recordIndexCounts = [];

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
	 * Logical fields and their SQL aliases, excluding projection-only values.
	 *
	 * @return array<string, string>
	 */
	public function getColumns(): array
	{
		return $this->getFetchMapping()->getColumns($this)->getFields();
	}

	/**
	 * Extract this branch's present logical fields from a raw SQL row.
	 *
	 * @param array<string, mixed> $sqlRow
	 * @return array<string, mixed>
	 */
	public function extractRow(array $sqlRow): array
	{
		return $this->getFetchMapping()->getColumns($this)->extract($sqlRow)[0];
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
	 * @return list<RelationLoadBranch>
	 */
	public function getChildren(): array
	{
		return $this->children;
	}

	protected function register(Record $record): Record
	{
		if ($this->contains($record)) {
			return $record;
		}
		$this->storedRecordIds[spl_object_id($record)] = true;
		$this->records[] = $record;

		return $record;
	}

	public function contains(Record $record): bool
	{
		return isset($this->storedRecordIds[spl_object_id($record)]);
	}

	public function ingest(CollectionInterface $collection, array $fields): Record
	{
		if ($this->managedRegistry !== null && $collection->getRegistry() !== $this->managedRegistry) {
			throw new InvalidArgumentException("Collection '{$collection->getName()}' belongs to a different Registry than this read.");
		}
		foreach ($fields as $field => $_) {
			if (! $collection->hasField($field)) {
				throw new InvalidArgumentException("Unknown logical field '{$field}' on '{$collection->getName()}'.");
			}
		}

		// Keyless positions expire with the load and have no session identity.
		return ! $collection->hasPrimaryKey() && $collection->getUniqueKeys() === []
			? new Record($collection, initialFields: $fields)
			: $this->store->ingest($collection, $fields);
	}

	public function place(array $fields, ?CollectionInterface $destination = null, ?array $projection = null, array $extras = []): ?Record
	{
		$collection = $destination ?? $this->getCollection();
		$record = $this->ingest($collection, $fields);
		if ($collection->hasPrimaryKey() && $this->extractTuple($record, $collection->getPrimaryKey()) === null) {
			return null;
		}
		$this->placements[spl_object_id($record)] = true;
		if ($projection !== null) {
			$this->projections ??= new WeakMap();
			$this->projections[$record] = $projection;
		}
		if ($extras !== []) {
			$this->mergeProjection($record, $extras);
		}

		return $this->parent === null ? $this->register($record) : $record;
	}

	protected function owns(Record $record, CollectionInterface $collection): bool
	{
		return isset($this->placements[spl_object_id($record)]) && $record->collection === $collection;
	}

	/** Read projection values only from this branch's scratch state. */
	public function readProjection(Record $record, string $alias, mixed &$value): bool
	{
		$extras = $this->extras[$record] ?? [];
		if (! array_key_exists($alias, $extras)) {
			return false;
		}
		$value = $extras[$alias];

		return true;
	}

	/**
	 * @param list<string> $fields
	 * @return list<scalar>|null
	 */
	public function extractTuple(Record $record, array $fields): ?array
	{
		$values = [];
		$hasNull = false;

		foreach ($fields as $field) {
			if (! $record->has($field)) {
				throw LoadRuntimeException::missingRecordField($field);
			}
			$value = $record->get($field);
			if ($value === null) {
				$hasNull = true;

				continue;
			}
			if (! is_scalar($value)) {
				throw LoadRuntimeException::nonScalarKeyValue($field, $value);
			}
			$values[] = $value;
		}

		return $hasNull ? null : $values;
	}

	public function mergeProjection(Record $record, array $extras, string $key = 'extras'): void
	{
		$map = match ($key) {
			'extras' => $this->extras ??= new WeakMap(),
			'expressions' => $this->expressions ??= new WeakMap(),
			default => throw new InvalidArgumentException("Unknown projection scratch key '{$key}'."),
		};
		$known = $map[$record] ?? [];
		foreach ($extras as $field => $value) {
			if (array_key_exists($field, $known) && ! ValueComparison::equals($known[$field], $value)) {
				throw new RuntimeException("Fetched projections disagree on '{$field}'.");
			}
			$known[$field] = $value;
		}
		$map[$record] = $known;
	}

	/**
	 * @return list<Record>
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
			$tuple = $this->extractTuple($record, $fields);

			if ($tuple === null) {
				continue;
			}

			$distinct[KeyEncoder::encodeTuple($tuple)] = array_combine($fields, $tuple);
		}

		return array_values($distinct);
	}

	/**
	 * Look up loaded records matching a scalar tuple for $fields.
	 *
	 * @param list<string> $fields
	 * @param list<scalar> $values
	 * @return list<Record>
	 */
	public function findRecordsByKey(array $fields, array $values): array
	{
		$indexKey = implode("\0", $fields);
		$indexedCount = $this->recordIndexCounts[$indexKey] ?? 0;
		$total = count($this->records);

		if ($indexedCount < $total) {
			for ($i = $indexedCount; $i < $total; ++$i) {
				$record = $this->records[$i];
				$tuple = $this->extractTuple($record, $fields);

				if ($tuple === null) {
					continue;
				}

				$this->recordIndexes[$indexKey][KeyEncoder::encodeTuple($tuple)][] = $record;
			}

			$this->recordIndexCounts[$indexKey] = $total;
		}

		return $this->recordIndexes[$indexKey][KeyEncoder::encodeTuple($values)] ?? [];
	}

	public function getChild(string $name): RelationLoadBranch
	{
		foreach ($this->children as $child) {
			if ($child->getSelection()->getName() === $name) {
				return $child->getResult();
			}
		}

		throw new LogicException("Unknown child '{$name}'.");
	}

	protected function addChild(RelationLoadBranch $child): void
	{
		$this->children[] = $child;
	}
}
