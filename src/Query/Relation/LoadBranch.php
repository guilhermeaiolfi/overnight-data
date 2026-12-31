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
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;
use WeakMap;

/** @internal Runtime execution node for one root or relation load level. */
abstract class LoadBranch
{
	protected ?array $rows = null;

	public function setRows(iterable $rows): void
	{
		$this->rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
	}

	public function getRows(): iterable
	{
		for ($level = $this; $level !== null; $level = $level->parent) {
			if ($level->rows !== null) {
				return $level->rows;
			}
			if ($level instanceof RelationLoadBranch && $level->hasOwnInput()) {
				throw new LoadRuntimeException("Unfinished input for {$level->getLabel()}.");
			}
		}

		throw new LoadRuntimeException("No input for {$this->getLabel()}.");
	}

	abstract public function getLabel(): string;

	public function clearRows(): void
	{
		$this->rows = null;
	}

	public function releaseRows(): void
	{
		$this->rows = null;
	}

	public function clearInput(): void
	{
		$this->releaseRows();
		foreach ($this->children as $child) {
			$child->clearInput();
		}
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

	/** @var array<array-key, true> */
	private array $storedRecordIds = [];

	private readonly ?Registry $managedRegistry;

	/** @var WeakMap<object, array<string, mixed>>|null */
	private ?WeakMap $extras = null;

	/** Release weak keys and scratch state even if a loader keeps the branch graph alive. */
	public function releaseSelections(): void
	{
		$this->releaseRows();
		$this->extras = null;
		$children = $this->children;
		foreach ($children as $child) {
			$child->releaseSelections();
		}
		$this->children = [];
	}

	public function isManaged(): bool
	{
		return $this->managedRegistry !== null;
	}

	private readonly ?LoadBranch $parent;

	/** @var array<int|string, Record> Keep unmatched loader fragments local to their branch. */
	private array $byIdentity = [];

	protected function __construct(
		?LoadBranch $parent = null,
		bool $managed = false,
	) {
		$this->parent = $parent;
		$this->managedRegistry = $managed ? $this->getCollection()->getRegistry() : $parent?->managedRegistry;
	}

	public function getParent(): ?LoadBranch
	{
		return $this->parent;
	}

	protected function getCurrent(Record $record): Record
	{
		return $this->byIdentity[$record->getIdentity()] ?? $record;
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

	/**
	 * Resolve visible child branches for $owner, promoting visible descendants through hidden intermediates.
	 *
	 * @return list<array{name: string, branch: RelationLoadBranch, many: bool, items: list<Record|array{target: Record, identity: string, sources: array<string, Record>, expressions: array}>, promoted: bool}>
	 */
	public function getVisibleChildren(Record $owner): array
	{
		$visible = [];
		foreach ($this->children as $level) {
			$child = $level->getResult();
			$items = $child->getMembers($owner);
			if ($child->getSelection()->isVisible()) {
				$visible[] = [
					'name' => $child->getSelection()->getName(),
					'branch' => $child,
					'many' => $child->returnsMany(),
					'items' => $items,
					'promoted' => false,
				];

				continue;
			}
			foreach ($child->collectPromoted($items, $child->returnsMany()) as $name => $entry) {
				$visible[] = [
					'name' => $name,
					'branch' => $entry['branch'],
					'many' => $entry['many'],
					'items' => array_values($entry['items']),
					'promoted' => true,
				];
			}
		}

		return $visible;
	}

	/**
	 * @param list<Record|array{target: Record, identity: string, sources: array<string, Record>, expressions: array}> $items
	 * @return array<string, array{branch: RelationLoadBranch, many: bool, items: array<int|string, Record|array{target: Record, identity: string, sources: array<string, Record>, expressions: array}>}>
	 */
	private function collectPromoted(array $items, bool $forceMany): array
	{
		$promoted = $this->defaultPromotions($forceMany);
		foreach ($items as $item) {
			$record = is_array($item) ? $item['target'] : $item;
			foreach ($this->children as $level) {
				$child = $level->getResult();
				$name = $child->getSelection()->getName();
				$childItems = $child->getMembers($record);
				if ($child->getSelection()->isVisible()) {
					foreach ($childItems as $target) {
						$identity = is_array($target) ? $target['identity'] : $target->getIdentity();
						$promoted[$name]['items'][$identity] ??= $target;
					}

					continue;
				}
				foreach ($child->collectPromoted($childItems, $forceMany || $child->returnsMany()) as $alias => $entry) {
					$promoted[$alias]['items'] += $entry['items'];
				}
			}
		}

		return $promoted;
	}

	/**
	 * @return array<string, array{branch: RelationLoadBranch, many: bool, items: array<int|string, Record|array{target: Record, identity: string, sources: array<string, Record>, expressions: array}>}>
	 */
	private function defaultPromotions(bool $forceMany): array
	{
		$promoted = [];
		foreach ($this->children as $level) {
			$child = $level->getResult();
			$name = $child->getSelection()->getName();
			if ($child->getSelection()->isVisible()) {
				$promoted[$name] = [
					'branch' => $child,
					'many' => $forceMany || $child->returnsMany(),
					'items' => [],
				];

				continue;
			}
			$promoted += $child->defaultPromotions($forceMany || $child->returnsMany());
		}

		return $promoted;
	}

	protected function register(Record $record): Record
	{
		if ($this->contains($record)) {
			return $record;
		}
		$this->storedRecordIds[spl_object_id($record->getKey() ?? $record)] = true;
		$this->records[] = $record;

		return $record;
	}

	public function contains(Record $record): bool
	{
		return isset($this->storedRecordIds[spl_object_id($record->getKey() ?? $record)]);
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

		$record = new Record($collection, initialFields: $fields);
		if (! $record->hasKey()) {
			return $record;
		}

		$id = $record->getIdentity();

		if (isset($this->byIdentity[$id])) {
			$record = $this->byIdentity[$id]->withValues($fields);
		}
		$this->byIdentity[$id] = $record;

		return $record;
	}

	/** Read projection values only from this branch's scratch state. */
	public function readProjection(Record $record, string $alias, mixed &$value): bool
	{
		$extras = $this->extras[$record->getKey() ?? $record] ?? [];
		if (! array_key_exists($alias, $extras)) {
			return false;
		}
		$value = $extras[$alias];

		return true;
	}

	protected function mergeExtras(Record $record, array $extras): void
	{
		self::mergeMap($this->extras, $record, $extras);
	}

	/**
	 * @param WeakMap<object, array<string, mixed>>|null $map
	 * @param array<string, mixed> $values
	 */
	protected static function mergeMap(?WeakMap &$map, Record $record, array $values): void
	{
		$map ??= new WeakMap();
		$known = $map[$record->getKey() ?? $record] ?? [];
		foreach ($values as $field => $value) {
			if (array_key_exists($field, $known) && $known[$field] !== $value) {
				throw new RuntimeException("Fetched projections disagree on '{$field}'.");
			}
			$known[$field] = $value;
		}
		$map[$record->getKey() ?? $record] = $known;
	}

	/**
	 * @return list<Record>
	 */
	public function getRecords(): array
	{
		return array_map($this->getCurrent(...), $this->records);
	}

	/**
	 * Extract ordered scalar values for $fields from $source. Returns null if any key field is null.
	 *
	 * @internal
	 * @param list<string> $fields
	 * @param Record|array<string, mixed> $source
	 * @return list<scalar>|null
	 */
	public static function extractKeyTuple(array $fields, Record|array $source): ?array
	{
		$values = [];
		$hasNull = false;

		foreach ($fields as $field) {
			if ($source instanceof Record) {
				if (! $source->has($field)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				$value = $source->get($field);
			} else {
				if (! array_key_exists($field, $source)) {
					throw LoadRuntimeException::missingRecordField($field);
				}
				$value = $source[$field];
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

		foreach ($this->getRecords() as $record) {
			$tuple = self::extractKeyTuple($fields, $record);

			if ($tuple === null) {
				continue;
			}

			$distinct[KeyTuple::encode($tuple)] = array_combine($fields, $tuple);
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
		$indexKey = KeyTuple::encodeSpec($fields);
		$indexedCount = $this->recordIndexCounts[$indexKey] ?? 0;
		$total = count($this->records);

		if ($indexedCount < $total) {
			for ($i = $indexedCount; $i < $total; ++$i) {
				$record = $this->getCurrent($this->records[$i]);
				$tuple = self::extractKeyTuple($fields, $record);

				if ($tuple === null) {
					continue;
				}

				$this->recordIndexes[$indexKey][KeyTuple::encode($tuple)][] = $record;
			}

			$this->recordIndexCounts[$indexKey] = $total;
		}

		return array_map($this->getCurrent(...), $this->recordIndexes[$indexKey][KeyTuple::encode($values)] ?? []);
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
