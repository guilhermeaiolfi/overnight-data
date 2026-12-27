<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordRead;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;
use stdClass;

abstract class LoadBranch
{
	/** @var array<string, mixed> */
	private array $saved = [];

	private ?array $rows = null;
	protected bool $expectsRows = false;
	protected ?iterable $batches = null;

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
			if ($level->hasOwnInput()) {
				throw new LoadRuntimeException("Unfinished input for {$level->label()}.");
			}
		}

		throw new LoadRuntimeException("No input for {$this->label()}.");
	}

	public function label(): string
	{
		return $this instanceof Load ? $this->selection->getPathKey() : $this->getCollection()->getName();
	}

	/** @param iterable<iterable> $batches */
	public function setBatches(iterable $batches): void
	{
		$this->rows = null;
		$this->batches = $batches;
	}

	/** @internal */
	public function hasOwnInput(): bool
	{
		return $this->expectsRows || $this->hasSuppliedRows();
	}

	/** @internal */
	public function hasSuppliedRows(): bool
	{
		return $this->rows !== null || $this->batches !== null;
	}

	/** @internal */
	public function batches(): iterable
	{
		if ($this->batches === null) {
			if ($this->expectsRows && $this->rows === null) {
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
		$this->expectsRows = false;
	}

	/** @internal */
	public function clearInput(): void
	{
		$this->releaseRows();
		$this->saved = [];
		$this->lastRecord = null;
		$this->lastFields = null;
	}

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
	 * @var list<Record>
	 */
	private array $records = [];

	/** @var array<int, true> Records ingested by this branch. */
	private array $placements = [];

	/** @var array<int, true> */
	private array $storedRecordIds = [];

	public readonly RecordRead $read;

	/** A distinct key for this branch's loader scratch state, independent of the reusable query. */
	private ?object $context = null;

	/** A distinct key for this branch's unified contextual Record::get() selection entries. */
	private ?object $readContext = null;

	/** @internal */
	public function context(): object
	{
		return $this->context ??= new stdClass();
	}

	/** @internal */
	public function readContext(): object
	{
		return $this->readContext ??= new stdClass();
	}

	/** @internal Release weak keys even if a loader keeps the branch graph alive. */
	public function releaseSelections(): void
	{
		$this->context = $this->readContext = null;
		foreach ($this->children as $child) {
			$child->releaseSelections();
		}
	}

	public readonly bool $managed;

	protected function __construct(
		public readonly ?LoadBranch $parent = null,
		?RecordRead $read = null,
	) {
		$this->managed = $parent?->managed ?? ($read !== null);
		$this->read = $read ?? $parent?->read ?? new RecordRead();
	}

	private array $recordIndexes = [];

	/**
	 * Record count at the time each index in {@see $recordIndexes} was populated.
	 *
	 * @var array<string, int>
	 */
	private array $recordIndexCounts = [];

	/**
	 * @internal Bind this branch's schema node for the current fetch.
	 */
	public function setRepresentationSchema(RepresentationSchema $schema): void
	{
		$this->representationSchema = $schema;
	}

	public function getRepresentationSchema(): RepresentationSchema
	{
		return $this->representationSchema ?? throw LoadRuntimeException::schemaMissing();
	}

	/** @internal */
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
	 * @return list<Load>
	 */
	public function getChildren(): array
	{
		return $this->children;
	}

	/** @return array<string, RelationLoadKnowledge> Includes selected relations with no matching children. */
	public function relationCoverage(Record $owner): array
	{
		$coverage = [];
		foreach ($this->children as $child) {
			$coverage[$child->selection->getName()] = $child->coverage($owner);
		}

		return $coverage;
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

	private ?Record $lastRecord = null;

	/** @var array<string, mixed>|null */
	private ?array $lastFields = null;

	/** @internal */
	public function ingestRecord(array $fields, ?CollectionInterface $destination = null, ?array $projection = null, array $extras = []): ?Record
	{
		$collection = $destination ?? $this->getCollection();
		// A join often repeats a complete keyed destination for consecutive items.
		if ($destination === null && $extras === [] && $this->lastRecord !== null && $this->lastFields === $fields) {
			return $this->lastRecord;
		}
		$record = $this->read->add($collection, $fields);
		$keyed = $collection->hasPrimaryKey();
		if ($keyed && $this->extractTuple($record, $collection->getPrimaryKey()) === null) {
			return null;
		}
		$this->placements[spl_object_id($record)] = true;
		if ($projection !== null) {
			$record->setContext($this->context(), ['projection' => $projection]);
		}
		if ($keyed && $destination === null && $extras === []) {
			$this->lastRecord = $record;
			$this->lastFields = $fields;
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

	public function fields(Record $record): array
	{
		return $this->read->fields($record);
	}

	public function readField(Record $record, string $field, mixed &$value): bool
	{
		return $this->read->read($record, $field, $value);
	}

	public function readValue(Record $record, string $key, mixed &$value): bool
	{
		if ($this->readField($record, $key, $value)) {
			return true;
		}
		$extras = $record->context($this->context())['extras'] ?? null;
		if ($extras !== null && array_key_exists($key, $extras)) {
			$value = $extras[$key];

			return true;
		}

		return false;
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
			if (! $this->readField($record, $field, $value)) {
				throw LoadRuntimeException::missingRecordField($field);
			}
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

	public function values(Record $record): array
	{
		$extras = $record->context($this->context())['extras'] ?? [];

		return $extras === [] ? $this->fields($record) : $this->fields($record) + $extras;
	}

	public function mergeProjection(Record $record, array $extras, string $key = 'extras'): void
	{
		$entry = $record->context($this->context()) ?? [];
		$known = $entry[$key] ?? [];
		foreach ($extras as $field => $value) {
			if (array_key_exists($field, $known) && $known[$field] !== $value && ! (is_object($value) && is_object($known[$field]) && $known[$field] == $value)) {
				throw new RuntimeException("Fetched projections disagree on '{$field}'.");
			}
			$known[$field] = $value;
		}
		$entry[$key] = $known;
		$record->setContext($this->context(), $entry);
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
