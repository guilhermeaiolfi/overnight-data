<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_diff;
use function array_key_last;
use function array_values;
use Closure;
use function count;
use InvalidArgumentException;
use function ksort;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Key;
use RuntimeException;
use function sort;
use const SORT_NUMERIC;
use const SORT_STRING;
use function spl_object_id;
use function str_replace;
use Throwable;
use WeakMap;

/**
 * Confirmed relational state per session: owns the latest version of each row
 * (by PK and unique keys declared on CollectionInterface), on-demand secondary indexes,
 * and slice coverage. Zero knowledge of relation types, joins, or DTOs.
 */
final class RecordStore implements RecordIndexInterface
{
	/** @var array<int, CollectionInterface> Keep indexed collections alive even for empty slices. */
	private array $collections = [];

	/** @var array<int, array<string, Record>> collectionId => hash => Record */
	private array $records = [];

	/** @var array<int, array<string, array<string, Key>>> collectionId => uniqueSpec => encodedTuple => Key */
	private array $uniqueIndexes = [];

	/** @var array<int, array<string, list<string>>> collectionId => indexSpec => fields (maintained and complete) */
	private array $declaredIndexes = [];

	/** @var array<int, true> Collections whose declared metadata indexes have been seeded. */
	private array $seededIndexes = [];

	/** @var array<int, array<string, array<string, array<int, Key>>>> collectionId => indexSpec => encodedTuple => position => Key */
	private array $secondaryIndexes = [];

	/** @var array<int, array<string, array<string, true>>> Slices with out-of-order insertions. */
	private array $unorderedSlices = [];

	private int $nextPosition = 0;

	/** @var array<int, array<string, array<string, RelationCoverage>>> collectionId => indexSpec => encodedTuple => coverage */
	private array $sliceCoverage = [];

	/** @var array<string, int> Positions survive changes to indexed tuples. */
	private array $positions = [];

	/** @var array<string, array<string, string>> Reverse indexes for removing a record's previous tuples. */
	private array $uniqueKeysByRow = [];

	/** @var array<string, array<string, string>> */
	private array $secondaryKeysByRow = [];

	private ?RecordStoreJournal $journal = null;

	private bool $locked = false;

	/** @var WeakMap<Key, true> Confirmed deletion follows retained versions, without retaining rows. */
	private WeakMap $deleted;

	public function __construct()
	{
		$this->deleted = new WeakMap();
	}

	public function find(Key $key): ?Record
	{
		return $this->records[spl_object_id($key->getCollection())][$key->getHash()] ?? null;
	}

	/** Resolve retained observations for live operations. Eviction is not deletion. */
	public function getCurrent(Record $record): Record
	{
		$key = $record->getKey();
		if ($key === null || $record->isDeleted()) {
			return $record;
		}
		if (isset($this->deleted[$key])) {
			return $record->asDeleted();
		}

		return $this->find($key) ?? $record;
	}

	/** @param array<string, mixed> $values */
	public function findUnique(CollectionInterface $collection, array $values): ?Record
	{
		return $this->findByAnyUniqueKey($collection, self::uniqueEntries($collection, $values));
	}

	public function query(CollectionInterface|RecordSlice $target): RecordQuery
	{
		if ($target instanceof RecordSlice) {
			return new RecordQuery($this, $target->getCollection(), $target);
		}

		return new RecordQuery($this, $target);
	}

	/**
	 * @internal
	 * @return array<array-key, Record>
	 */
	public function readRecords(CollectionInterface $collection, ?RecordSlice $slice, bool $ordered): array
	{
		if ($slice === null) {
			return $this->records[spl_object_id($collection)] ?? [];
		}

		$spec = $slice->getSpec();
		$encoded = $slice->getEncodedValues();
		if (self::isDeclaredUniqueKey($collection, $spec)) {
			$hit = $this->uniqueIndexes[spl_object_id($collection)][$spec][$encoded] ?? null;

			return $hit === null ? [] : [$this->find($hit)];
		}

		$this->ensureIndex($collection, $slice->getFields());
		$id = $this->collectionId($collection);
		if ($ordered && isset($this->unorderedSlices[$id][$spec][$encoded])) {
			ksort($this->secondaryIndexes[$id][$spec][$encoded], SORT_NUMERIC);
			unset($this->unorderedSlices[$id][$spec][$encoded]);
		}

		return array_map($this->find(...), $this->secondaryIndexes[$id][$spec][$encoded] ?? []);
	}

	/**
	 * Prevent store mutations and new-identity registration until unlocked.
	 */
	public function lock(): void
	{
		if ($this->locked) {
			throw new LogicException('RecordStore is already locked.');
		}
		if ($this->journal !== null) {
			throw new LogicException('Cannot lock RecordStore during an atomic operation.');
		}
		$this->locked = true;
	}

	public function unlock(): void
	{
		$this->locked = false;
	}

	public function isLocked(): bool
	{
		return $this->locked;
	}

	public function assertUnlocked(string $message = 'RecordStore is locked.'): void
	{
		if ($this->locked) {
			throw new LogicException($message);
		}
	}

	public function inAtomic(): bool
	{
		return $this->journal !== null;
	}

	/**
	 * @internal Access the active atomic savepoint participant, or null outside atomic().
	 *
	 * @template T of object
	 * @param Closure(): T $create
	 * @param Closure(T, T): void $absorb
	 * @param Closure(T): void $rollback
	 * @return T|null
	 */
	public function savepoint(string $key, Closure $create, Closure $absorb, Closure $rollback): ?object
	{
		return $this->journal?->participant($key, $create, $absorb, $rollback);
	}

	/**
	 * Roll back store mutations in place, including changes made by successful nested scopes.
	 *
	 * @template T
	 * @param Closure(): T $operation
	 * @return T
	 */
	public function atomic(Closure $operation): mixed
	{
		$this->assertUnlocked('Cannot start an atomic operation while RecordStore is locked.');
		$parent = $this->journal;
		$collections = $this->collections;
		$indexes = $this->declaredIndexes;
		$seeded = $this->seededIndexes;
		$scope = $this->journal = new RecordStoreJournal();

		try {
			$result = $operation();
			$parent?->absorb($scope);

			return $result;
		} catch (Throwable $error) {
			$scope->rollback();
			$this->collections = $collections;
			$this->declaredIndexes = $indexes;
			$this->seededIndexes = $seeded;
			$this->rebuildIndexes();

			throw $error;
		} finally {
			$this->journal = $parent;
		}
	}

	/** Rebuild only on rollback so successful reads never copy the full index maps. */
	private function rebuildIndexes(): void
	{
		$this->uniqueIndexes = [];
		$this->secondaryIndexes = [];
		$this->unorderedSlices = [];
		$this->positions = $this->uniqueKeysByRow = $this->secondaryKeysByRow = [];
		$this->nextPosition = 0;
		foreach ($this->records as $rows) {
			foreach ($rows as $record) {
				$this->index($record);
			}
		}
	}

	private function collectionId(CollectionInterface $collection): int
	{
		$id = spl_object_id($collection);
		$this->collections[$id] ??= $collection;

		return $id;
	}

	/** @internal */
	public function contains(Record $record): bool
	{
		return ($key = $record->getKey()) !== null && $this->find($key) !== null && ! $record->isDeleted() && ! isset($this->deleted[$key]);
	}

	/**
	 * @internal Reconcile the exact members of one branch after correlation.
	 * @param list<Record> $members
	 * @param list<array{slice: RecordSlice, coverage: RelationCoverage}> $slices
	 */
	public function reconcileRead(CollectionInterface $collection, array $members, array $slices): void
	{
		$this->assertUnlocked();
		$seen = [];
		foreach ($members as $member) {
			$seen[$member->getIdentityHash()] = true;
		}
		foreach ($slices as $entry) {
			$slice = $entry['slice'];
			$coverage = $entry['coverage'];
			if ($slice->getCollection() !== $collection) {
				throw new InvalidArgumentException('RecordSlice belongs to another collection.');
			}
			$fields = $slice->getFields();
			if ($coverage === RelationCoverage::Full) {
				foreach ($this->query($slice) as $record) {
					if (isset($seen[$record->getIdentityHash()])) {
						continue;
					}
					// The old tuple left this slice. Do not infer DELETE.
					if ($collection->hasPrimaryKey() && array_diff($fields, $collection->getPrimaryKey()) === []) {
						$this->evict($record);
					} else {
						$this->index($record->withoutFields($fields));
					}
				}
			} elseif ($this->readCoverage($slice) === RelationCoverage::Full) {
				// A partial projection does not replace earlier full knowledge.
				continue;
			}
			$this->markCoverage($slice, $coverage);
		}
	}

	/** Return the latest version or register the confirmed primary fields. */
	public function identify(Key $key): Record
	{
		$record = $this->find($key);
		if ($record !== null) {
			return $record;
		}
		$this->assertUnlocked('Cannot register a new identity while RecordStore is locked.');

		return $this->ingest($key->getCollection(), $key->getValues());
	}

	/**
	 * @internal During flush, ingest permits only an existing, unchanged row.
	 * @param array<string, mixed> $fields
	 * @param Closure(Record): mixed $attach
	 */
	public function ingestAndAttach(CollectionInterface $collection, array $fields, Closure $attach): Record
	{
		$operation = function () use ($collection, $fields, $attach): Record {
			$record = $this->ingest($collection, $fields);
			$attach($record);

			return $record;
		};

		return $this->locked ? $operation() : $this->atomic($operation);
	}

	/**
	 * Ingest a confirmed row (from a read or post-commit publication).
	 * Resolve an existing row by any complete unique tuple. A new row enters the store only with a primary key.
	 * Preserves omitted fields (absent !== null).
	 *
	 * @param array<string, mixed> $confirmedFields
	 */
	public function ingest(CollectionInterface $collection, array $confirmedFields, ?Record $targetRecord = null): Record
	{
		if ($targetRecord !== null && $targetRecord->collection !== $collection) {
			throw new LogicException('Target record belongs to another collection.');
		}
		// Completing a partial key can reveal a newer managed row. Only the
		// fields confirmed by this call may override that row.
		if ($targetRecord !== null && ! $targetRecord->hasKey() && $collection->hasPrimaryKey()) {
			$targetRecord = $targetRecord->withValues($confirmedFields);
		}
		$target = $targetRecord === null ? null : $this->getCurrent($targetRecord);
		if ($target?->isDeleted()) {
			throw new LogicException("Cannot ingest into a deleted Record on '{$collection->getName()}'.");
		}
		$matched = $this->findUnique($collection, $confirmedFields);
		if ($this->locked) {
			// Attaching a projection to known values must not publish or replace a record.
			$record = $target ?? $matched;
			if ($record === null || $record->collection !== $collection || ! $this->contains($record)) {
				throw new LogicException('Cannot attach a new row while RecordStore is locked.');
			}
			foreach ($confirmedFields as $field => $value) {
				if (! $record->has($field) || $record->get($field) !== $value) {
					throw new LogicException('Only confirmed values already in RecordStore can be attached while it is locked.');
				}
			}

			return $record;
		}

		if ($target !== null && $matched !== null && ! $target->sameRow($matched)) {
			throw new RuntimeException("Identity collision on '{$collection->getName()}': confirmed row matches a different managed Record.");
		}

		$previous = $matched ?? $target;
		$record = $previous?->withValues($confirmedFields) ?? new Record($collection, initialFields: $confirmedFields);
		if ($record->hasKey() && ($previous !== $record || ! $this->contains($record))) {
			$this->index($record);
		}

		return $record;
	}

	/**
	 * Remove a Record from memory and all indexes WITHOUT marking it deleted
	 * (unknown state: downgrades Full coverage of affected slices while preserving others).
	 */
	public function evict(Record $record): void
	{
		$this->assertUnlocked();
		if ($this->contains($record)) {
			$this->detach($this->getCurrent($record), downgradeFullSlices: true);
		}
	}

	/**
	 * Remove a confirmed deletion from the indexes. Retained observations stay unchanged.
	 * Because deletion was confirmed in storage, Full slices remain Full (even if empty).
	 */
	public function remove(Record $record): void
	{
		$this->assertUnlocked();
		$record = $this->getCurrent($record);
		$key = $record->getKey();
		if ($key !== null && ! $record->isDeleted()) {
			$this->journal?->remember('delete:' . spl_object_id($key), function () use ($key): void {
				unset($this->deleted[$key]);
			});
			$this->deleted[$key] = true;
			$this->detach($record, downgradeFullSlices: false);
		}
	}

	private function detach(Record $record, bool $downgradeFullSlices): void
	{
		$row = $record->getIdentityHash();
		$collectionId = $this->collectionId($record->collection);
		if ($downgradeFullSlices) {
			foreach ($this->secondaryKeysByRow[$row] ?? [] as $spec => $encoded) {
				if (($this->sliceCoverage[$collectionId][$spec][$encoded] ?? null) === RelationCoverage::Full) {
					$this->setCoverage($collectionId, $spec, $encoded, RelationCoverage::Unknown);
				}
			}
		}

		if ($this->journal !== null) {
			$rows = $this->records[$collectionId] ?? [];
			$this->journal->remember("order:$collectionId", function () use ($rows, $collectionId): void {
				$this->records[$collectionId] = $rows;
			});
		}
		$this->deindex($record);
		unset($this->records[$collectionId][$record->getKey()->getHash()]);
	}

	public function followPath(Record $owner, array $links): array
	{
		if ($links === []) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}

		$result = $this->follow($owner, $links[0]);
		foreach (array_slice($links, 1) as $link) {
			$members = [];
			foreach ($result['members'] as $source) {
				$next = $this->follow($source, $link);
				if ($next['coverage'] !== RelationCoverage::Full) {
					$result['coverage'] = RelationCoverage::Partial;
				}
				foreach ($next['members'] as $member) {
					$members[$member->getIdentityHash()] = $member;
				}
			}
			$result['members'] = array_values($members);
		}

		return $result;
	}

	public function follow(Record $source, RelationSchema $link): array
	{
		if ($source->collection !== $link->source) {
			throw new LogicException('Cannot follow a link from another collection.');
		}

		$source = $this->getCurrent($source);
		if ($source->isDeleted()) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}
		$left = $link->keys->getLeftFields();
		$right = $link->keys->getRightFields();
		$tuple = $source->getScalarTuple($left);
		if ($tuple === null) {
			$knownNull = false;
			foreach ($left as $field) {
				if (! $source->has($field)) {
					return ['members' => [], 'coverage' => RelationCoverage::Unknown];
				}
				$knownNull = $knownNull || $source->get($field) === null;
			}

			return ['members' => [], 'coverage' => $knownNull && $link->referenceSide === ReferenceSide::SOURCE
				? RelationCoverage::Full
				: RelationCoverage::Unknown];
		}

		$slice = new RecordSlice($link->target, $right, $tuple);
		if ($link->referenceSide === ReferenceSide::SOURCE && $link->cardinality->isSingle() && self::isDeclaredUniqueKey($link->target, $slice->getSpec())) {
			$target = $this->uniqueIndexes[$this->collectionId($link->target)][$slice->getSpec()][$slice->getEncodedValues()] ?? null;

			return $target === null
				? ['members' => [], 'coverage' => RelationCoverage::Partial]
				: ['members' => [$this->find($target)], 'coverage' => RelationCoverage::Full];
		}

		$members = $this->query($slice)->getAll();
		if ($link->cardinality->isSingle() && count($members) > 1) {
			throw new RuntimeException("Singular link from '{$link->source->getName()}' to '{$link->target->getName()}' has more than one target.");
		}

		return ['members' => $members, 'coverage' => $this->readCoverage($slice)];
	}

	/**
	 * Record explicit coverage (Full or Partial, including empty) or reset it to Unknown.
	 */
	public function markCoverage(RecordSlice $slice, RelationCoverage $coverage): void
	{
		$this->assertUnlocked();
		$collection = $slice->getCollection();
		$spec = $this->ensureIndex($collection, $slice->getFields());

		$this->setCoverage($this->collectionId($collection), $spec, $slice->getEncodedValues(), $coverage);
	}

	private function setCoverage(int $id, string $spec, string $tuple, RelationCoverage $coverage): void
	{
		$previous = $this->sliceCoverage[$id][$spec][$tuple] ?? RelationCoverage::Unknown;
		if ($previous === $coverage) {
			return;
		}
		$this->journal?->remember("slice:$id:" . strlen($spec) . ":$spec$tuple", function () use ($id, $spec, $tuple, $previous): void {
			$this->writeCoverage($id, $spec, $tuple, $previous);
		});
		$this->writeCoverage($id, $spec, $tuple, $coverage);
	}

	private function writeCoverage(int $id, string $spec, string $tuple, RelationCoverage $coverage): void
	{
		if ($coverage === RelationCoverage::Unknown) {
			unset($this->sliceCoverage[$id][$spec][$tuple]);
		} else {
			$this->sliceCoverage[$id][$spec][$tuple] = $coverage;
		}
	}

	/** @internal */
	public function readCoverage(RecordSlice $slice): RelationCoverage
	{
		$collection = $slice->getCollection();
		$spec = $this->ensureIndex($collection, $slice->getFields());
		$encoded = $slice->getEncodedValues();
		$collectionId = $this->collectionId($collection);

		$explicit = $this->sliceCoverage[$collectionId][$spec][$encoded] ?? null;
		if ($explicit === RelationCoverage::Full || $explicit === RelationCoverage::Partial) {
			return $explicit;
		}

		if (($this->secondaryIndexes[$collectionId][$spec][$encoded] ?? []) !== []) {
			return RelationCoverage::Partial;
		}

		return RelationCoverage::Unknown;
	}

	/**
	 * @return list<list<string>> Fields of every secondary index currently maintained for this collection.
	 */
	public function getIndexedFields(CollectionInterface $collection): array
	{
		return array_values($this->declaredIndexes[$this->collectionId($collection)] ?? []);
	}

	/** Invalidate slice coverage for a collection after an arbitrary collective write. */
	public function invalidateCollection(CollectionInterface $collection): void
	{
		$this->assertUnlocked();
		$id = $this->collectionId($collection);
		if ($this->journal !== null && isset($this->sliceCoverage[$id])) {
			$previous = $this->sliceCoverage[$id];
			$this->journal->remember("coverage:$id", function () use ($id, $previous): void {
				$this->sliceCoverage[$id] = $previous;
			});
		}
		unset($this->sliceCoverage[$id]);
	}

	/**
	 * Ensure the secondary index exists and is backfilled for every record already in the collection.
	 *
	 * @param list<string> $fields
	 */
	private function ensureIndex(CollectionInterface $collection, array $fields): string
	{
		$this->seedDeclaredIndexes($collection);
		$collectionId = $this->collectionId($collection);
		$fields = self::canonicalFields($fields);
		$spec = KeyTuple::encodeSpec($fields);
		if (isset($this->declaredIndexes[$collectionId][$spec])) {
			return $spec;
		}

		$this->declaredIndexes[$collectionId][$spec] = $fields;

		// Backfill every record already hydrated in this collection so the index is complete.
		foreach ($this->records[$collectionId] ?? [] as $record) {
			$row = $record->getIdentityHash();
			$tuple = $record->getScalarTuple($fields);
			if ($tuple === null) {
				continue;
			}
			$encoded = KeyTuple::encode($tuple);
			$position = $this->positions[$row];
			$this->secondaryIndexes[$collectionId][$spec][$encoded][$position] = $record->getKey();
			$this->secondaryKeysByRow[$row][$spec] = $encoded;
		}

		return $spec;
	}

	private function seedDeclaredIndexes(CollectionInterface $collection): void
	{
		$collectionId = $this->collectionId($collection);
		if (isset($this->seededIndexes[$collectionId])) {
			return;
		}
		$this->seededIndexes[$collectionId] = true;
		$this->declaredIndexes[$collectionId] ??= [];
		foreach ($collection->getIndexes() as $idx) {
			$fields = self::canonicalFields($idx['fields']);
			$this->declaredIndexes[$collectionId][KeyTuple::encodeSpec($fields)] = $fields;
		}
	}

	/**
	 * @param list<string> $fields
	 * @return list<string>
	 */
	private static function canonicalFields(array $fields): array
	{
		$sorted = array_values($fields);
		sort($sorted, SORT_STRING);

		return $sorted;
	}

	private static function isDeclaredUniqueKey(CollectionInterface $collection, string $spec): bool
	{
		foreach ($collection->getUniqueKeys() as $key) {
			if (KeyTuple::encodeSpec(self::canonicalFields($key)) === $spec) {
				return true;
			}
		}

		return false;
	}

	/** @return array<string, string> Canonical key specification to encoded tuple. */
	private static function uniqueEntries(CollectionInterface $collection, array $fields): array
	{
		$entries = [];
		foreach ($collection->getUniqueKeys() as $key) {
			$sorted = self::canonicalFields($key);
			$tuple = KeyTuple::extract($sorted, $fields);
			if ($tuple !== null) {
				$entries[KeyTuple::encodeSpec($sorted)] = KeyTuple::encode($tuple);
			}
		}

		return $entries;
	}

	private function validateUniqueEntries(Record $record, array $entries): void
	{
		$id = spl_object_id($record->collection);
		foreach ($entries as $spec => $encoded) {
			$existing = $this->uniqueIndexes[$id][$spec][$encoded] ?? null;
			if ($existing !== null && ! $existing->equals($record->getKey())) {
				$fields = str_replace("\0", ', ', $spec);

				throw new RuntimeException("Unique key violation in RecordStore on '{$record->collection->getName()}' ({$fields}).");
			}
		}
	}

	private function findByAnyUniqueKey(CollectionInterface $collection, array $entries): ?Record
	{
		$found = null;
		$id = spl_object_id($collection);
		foreach ($entries as $spec => $encoded) {
			$candidate = $this->uniqueIndexes[$id][$spec][$encoded] ?? null;
			if ($candidate !== null) {
				if ($found !== null && ! $found->equals($candidate)) {
					throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
				}
				$found = $candidate;
			}
		}

		return $found === null ? null : $this->find($found);
	}

	private function index(Record $record): void
	{
		$col = $record->collection;
		$collectionId = $this->collectionId($col);
		$key = $record->getKey() ?? throw new LogicException('Only identified rows can enter RecordStore.');
		$hash = $key->getHash();
		$row = $record->getIdentityHash();
		$uniqueEntries = self::uniqueEntries($col, $record->getFields());
		$this->validateUniqueEntries($record, $uniqueEntries);
		if ($this->journal !== null) {
			$previous = $this->records[$collectionId][$hash] ?? null;
			$this->journal->remember("row:$row", function () use ($collectionId, $hash, $previous): void {
				if ($previous === null) {
					unset($this->records[$collectionId][$hash]);
				} else {
					$this->records[$collectionId][$hash] = $previous;
				}
			});
		}
		// A changed tuple keeps its place in the collection. Rebuilds visit records in that same order.
		$position = $this->positions[$row] ?? $this->nextPosition++;
		$this->deindex($record);
		$this->records[$collectionId][$hash] = $record;
		$this->seedDeclaredIndexes($col);

		foreach ($uniqueEntries as $spec => $encoded) {
			$this->uniqueIndexes[$collectionId][$spec][$encoded] = $key;
		}

		$secondaryEntries = [];
		foreach ($this->declaredIndexes[$collectionId] as $spec => $idxCols) {
			$tuple = $record->getScalarTuple($idxCols);
			if ($tuple === null) {
				continue;
			}
			$encoded = KeyTuple::encode($tuple);
			$last = array_key_last($this->secondaryIndexes[$collectionId][$spec][$encoded] ?? []);
			if ($last !== null && $last > $position) {
				$this->unorderedSlices[$collectionId][$spec][$encoded] = true;
			}
			$this->secondaryIndexes[$collectionId][$spec][$encoded][$position] = $record->getKey();
			$secondaryEntries[$spec] = $encoded;
		}

		$this->positions[$row] = $position;
		$this->uniqueKeysByRow[$row] = $uniqueEntries;
		if ($secondaryEntries !== []) {
			$this->secondaryKeysByRow[$row] = $secondaryEntries;
		}
	}

	private function deindex(Record $record): void
	{
		$row = $record->getIdentityHash();
		if (! isset($this->positions[$row])) {
			return;
		}

		$collectionId = $this->collectionId($record->collection);
		foreach ($this->uniqueKeysByRow[$row] as $spec => $encoded) {
			if (($this->uniqueIndexes[$collectionId][$spec][$encoded] ?? null)?->equals($record->getKey())) {
				unset($this->uniqueIndexes[$collectionId][$spec][$encoded]);
			}
		}

		foreach ($this->secondaryKeysByRow[$row] ?? [] as $spec => $encoded) {
			unset($this->secondaryIndexes[$collectionId][$spec][$encoded][$this->positions[$row]]);
			if (($this->secondaryIndexes[$collectionId][$spec][$encoded] ?? []) === []) {
				unset($this->secondaryIndexes[$collectionId][$spec][$encoded]);
				unset($this->unorderedSlices[$collectionId][$spec][$encoded]);
			}
		}

		unset($this->positions[$row], $this->uniqueKeysByRow[$row], $this->secondaryKeysByRow[$row]);
	}
}
