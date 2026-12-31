<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_diff;
use function array_key_exists;
use function array_key_last;
use function array_values;
use Closure;
use function count;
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

/**
 * Confirmed relational state per session: owns the latest version of each row
 * (by PK and unique keys declared on CollectionInterface), on-demand secondary indexes,
 * and slice coverage. Zero knowledge of relation types, joins, or DTOs.
 */
final class RecordStore implements RecordIndexInterface
{
	private StoreState $state;
	private bool $locked = false;

	private bool $atomic = false;

	public function __construct()
	{
		$this->state = new StoreState();
	}

	public function find(Key $key): ?Record
	{
		return $this->state->records[spl_object_id($key->getCollection())][$key->getHash()] ?? null;
	}

	/** Versions share a Key instance. A later row reusing its values has a new Key. */
	public function isDeleted(Record $record): bool
	{
		$key = $record->getKey();

		return $key !== null && isset($this->state->deleted[$key]);
	}

	/** A deleted observation must never resolve to a replacement with the same primary key. */
	public function getCurrent(Record $record): Record
	{
		$key = $record->getKey();
		if ($key === null || $this->isDeleted($record)) {
			return $record;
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
			return $this->state->records[spl_object_id($collection)] ?? [];
		}

		$spec = $slice->getSpec();
		$encoded = $slice->getEncodedValues();
		if (self::isDeclaredUniqueKey($collection, $spec)) {
			$hit = $this->state->uniqueIndexes[spl_object_id($collection)][$spec][$encoded] ?? null;

			return $hit === null ? [] : [$this->find($hit)];
		}

		$this->ensureIndex($collection, $slice->getFields());
		$id = $this->collectionId($collection);
		if ($ordered && isset($this->state->unorderedSlices[$id][$spec][$encoded])) {
			ksort($this->state->secondaryIndexes[$id][$spec][$encoded], SORT_NUMERIC);
			unset($this->state->unorderedSlices[$id][$spec][$encoded]);
		}

		return array_map($this->find(...), $this->state->secondaryIndexes[$id][$spec][$encoded] ?? []);
	}

	/**
	 * Prevent store mutations and new-identity registration until unlocked.
	 */
	public function lock(): void
	{
		if ($this->locked) {
			throw new LogicException('RecordStore is already locked.');
		}
		if ($this->inAtomic()) {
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
		return $this->atomic;
	}

	/**
	 * @internal Execute against an isolated store. Return only after the database
	 * confirms commit. An exception discards the fork, including its indexes.
	 *
	 * @template T
	 * @param Closure(self): T $operation
	 * @return T
	 */
	public function transaction(Closure $operation): mixed
	{
		$this->lock();

		try {
			$working = $this->fork();
			$result = $operation($working);
			$this->commit($working);

			return $result;
		} finally {
			$this->unlock();
		}
	}

	private function __clone()
	{
		$this->state = clone $this->state;
	}

	private function fork(): self
	{
		$working = clone $this;
		$working->locked = false;

		return $working;
	}

	private function commit(self $working): void
	{
		// Transfer ownership without leaving a second mutable handle to the committed state.
		[$this->state, $working->state] = [$working->state, $this->state];
	}

	/**
	 * Batch reads use the same store handle throughout materialization.
	 * A failed scope restores the previous state in one assignment.
	 *
	 * @template T
	 * @param Closure(): T $operation
	 * @return T
	 */
	public function atomic(Closure $operation): mixed
	{
		$this->assertUnlocked('Cannot start an atomic operation while RecordStore is locked.');
		$previous = $this->state;
		$this->state = clone $previous;
		$outer = $this->atomic;
		$this->atomic = true;

		try {
			return $operation();
		} catch (Throwable $error) {
			$this->state = $previous;

			throw $error;
		} finally {
			$this->atomic = $outer;
		}
	}

	private function collectionId(CollectionInterface $collection): int
	{
		$id = spl_object_id($collection);
		$this->state->collections[$id] ??= $collection;

		return $id;
	}

	/** @internal */
	public function contains(Record $record): bool
	{
		return ($key = $record->getKey()) !== null && ! $this->isDeleted($record) && $this->find($key) !== null;
	}

	/**
	 * Reconcile the members of one observed slice, including a complete empty result.
	 * @internal
	 * @param list<Record> $members
	 */
	public function reconcileRead(RecordSlice $slice, RelationCoverage $coverage, array $members): void
	{
		$this->assertUnlocked();
		if ($coverage === RelationCoverage::Full) {
			$collection = $slice->getCollection();
			$fields = $slice->getFields();
			$seen = [];
			foreach ($members as $member) {
				$seen[$member->getIdentity()] = true;
			}
			foreach ($this->query($slice) as $record) {
				if (isset($seen[$record->getIdentity()])) {
					continue;
				}
				// The old tuple left this slice. Do not infer DELETE.
				if ($collection->hasPrimaryKey() && array_diff($fields, $collection->getPrimaryKey()) === []) {
					$this->remove($record);
				} else {
					$this->index($record->withoutFields($fields));
				}
			}
		} elseif ($this->readCoverage($slice) === RelationCoverage::Full) {
			return;
		}
		$this->markCoverage($slice, $coverage);
	}

	/** Return the latest version or register the confirmed primary fields. */
	public function identify(Key $key): Record
	{
		$record = $this->find($key);
		if ($record !== null) {
			return $record;
		}
		$this->assertUnlocked('Cannot register a new identity while RecordStore is locked.');

		$record = $this->ingest($key->getCollection(), $key->getValues());
		$this->state->unconfirmed[$record->getIdentity()] = true;

		return $record;
	}

	/** Registering an identity alone does not establish that a row exists. */
	public function isConfirmed(Record $record): bool
	{
		return $this->contains($record) && ! isset($this->state->unconfirmed[$record->getIdentity()]);
	}

	/**
	 * Ingest a confirmed row (from a read or write result).
	 * Resolve an existing row by any complete unique tuple. A new row enters the store only with a primary key.
	 * Preserves omitted fields (absent !== null).
	 *
	 * @param array<string, mixed> $confirmedFields
	 */
	public function ingest(CollectionInterface $collection, array $confirmedFields, ?Record $targetRecord = null): Record
	{
		if ($this->locked) {
			if ($targetRecord !== null && $targetRecord->collection !== $collection) {
				throw new LogicException('Target record belongs to another collection.');
			}
			if ($targetRecord !== null && ! $targetRecord->hasKey() && $collection->hasPrimaryKey()) {
				$targetRecord = $targetRecord->withValues($confirmedFields);
			}
			$target = $targetRecord === null ? null : $this->getCurrent($targetRecord);
			if ($target !== null && $this->isDeleted($target)) {
				throw new LogicException("Cannot ingest into a deleted Record on '{$collection->getName()}'.");
			}
			$matched = $this->findUnique($collection, $confirmedFields);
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

		[$record, $uniqueEntries] = $this->resolveIngest($collection, $confirmedFields, $targetRecord);
		$key = $record->getKey();
		if ($key !== null && $this->find($key) !== $record) {
			$collectionId = $this->collectionId($collection);
			$row = $key->getHash();
			$position = $this->state->positions[$collectionId][$row] ?? $this->state->nextPosition++;
			$this->deindex($record, $row);
			$this->writeIndex($record, $uniqueEntries, $position);
		}
		if ($this->state->unconfirmed !== []) {
			unset($this->state->unconfirmed[$record->getIdentity()]);
		}

		return $record;
	}

	/**
	 * Atomically ingest a batch of identified records and reconcile observed slices
	 * without cloning StoreState. Validates every record and unique constraint before mutating.
	 *
	 * @param iterable<Record> $records
	 * @param iterable<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}> $slices
	 */
	public function ingestAll(iterable $records, iterable $slices = [], bool $confirm = true): void
	{
		$this->assertUnlocked('Cannot publish reads to RecordStore while it is locked.');

		$batch = [];
		foreach ($records as $record) {
			if ($record->hasKey()) {
				$batch[] = $record;
			}
		}
		$sliceBatch = [];
		foreach ($slices as $entry) {
			$sliceBatch[] = $entry;
		}
		if ($batch === [] && $sliceBatch === []) {
			return;
		}
		if (count($batch) === 1 && $sliceBatch === []) {
			$incoming = $batch[0];
			if ($confirm) {
				$this->ingest($incoming->collection, $incoming->getFields(), $incoming);

				return;
			}
			[$record, $uniqueEntries] = $this->resolveIngest($incoming->collection, [], $incoming);
			$key = $record->getKey();
			if ($key !== null && $this->find($key) === null) {
				$this->writeIndex($record, $uniqueEntries, $this->state->nextPosition++);
				$this->state->unconfirmed[$record->getIdentity()] = true;
			}

			return;
		}

		/** @var array<int, array<string, Record>> $stagedRecords */
		$stagedRecords = [];
		/** @var array<int, array<string, array<string, ?Key>>> $stagedUnique */
		$stagedUnique = [];
		/** @var array<int, array<string, array<string, string>>> $stagedUniqueByRow */
		$stagedUniqueByRow = [];
		/** @var array<string, array{int, string}> $order */
		$order = [];
		/** @var array<string, true> $newlyRegistered */
		$newlyRegistered = [];

		foreach ($batch as $incoming) {
			$collection = $incoming->collection;
			$fields = $confirm ? $incoming->getFields() : [];
			[$record, $uniqueEntries] = $this->resolveIngest($collection, $fields, $incoming, $stagedRecords, $stagedUnique);
			$key = $record->getKey();
			if ($key === null) {
				continue;
			}
			$collectionId = spl_object_id($collection);
			$row = $key->getHash();
			$slot = $collectionId . ':' . $row;
			$existing = $stagedRecords[$collectionId][$row] ?? $this->state->records[$collectionId][$row] ?? null;
			if ($existing === $record) {
				if ($confirm && isset($this->state->unconfirmed[$record->getIdentity()])) {
					$order[$slot] ??= [$collectionId, $row];
					$stagedRecords[$collectionId][$row] = $record;
					$stagedUniqueByRow[$collectionId][$row] ??= $uniqueEntries;
				}

				continue;
			}

			$previousUnique = $stagedUniqueByRow[$collectionId][$row] ?? $this->state->uniqueKeysByRow[$collectionId][$row] ?? [];
			foreach ($previousUnique as $spec => $encoded) {
				$owner = $this->lookupUnique($collectionId, $spec, $encoded, $stagedUnique);
				if ($owner !== null && $owner->equals($key)) {
					$stagedUnique[$collectionId][$spec][$encoded] = null;
				}
			}
			foreach ($uniqueEntries as $spec => $encoded) {
				$stagedUnique[$collectionId][$spec][$encoded] = $key;
			}

			if (! isset($order[$slot])) {
				$order[$slot] = [$collectionId, $row];
				if ($existing === null) {
					$newlyRegistered[$slot] = true;
				}
			}
			$stagedRecords[$collectionId][$row] = $record;
			$stagedUniqueByRow[$collectionId][$row] = $uniqueEntries;
		}

		// Apply phase: infallible — every record, key, and unique constraint is already verified.
		/** @var array<string, int> $savedPositions */
		$savedPositions = [];
		foreach ($order as $slot => [$collectionId, $row]) {
			$current = $this->state->records[$collectionId][$row] ?? null;
			if ($current !== null && $current !== $stagedRecords[$collectionId][$row]) {
				$savedPositions[$slot] = $this->state->positions[$collectionId][$row];
				$this->deindex($current, $row);
			}
		}

		foreach ($order as $slot => [$collectionId, $row]) {
			$record = $stagedRecords[$collectionId][$row];
			if (($this->state->records[$collectionId][$row] ?? null) !== $record) {
				$position = $savedPositions[$slot] ?? $this->state->nextPosition++;
				$this->writeIndex($record, $stagedUniqueByRow[$collectionId][$row], $position);
			}
			if ($confirm) {
				if ($this->state->unconfirmed !== []) {
					unset($this->state->unconfirmed[$record->getIdentity()]);
				}
			} elseif (isset($newlyRegistered[$slot])) {
				$this->state->unconfirmed[$record->getIdentity()] = true;
			}
		}

		foreach ($sliceBatch as ['slice' => $slice, 'coverage' => $coverage, 'members' => $members]) {
			$this->reconcileRead($slice, $coverage, $members);
		}
	}

	/**
	 * Forget a row and downgrade affected Full slices. When deletion is confirmed,
	 * remember it for retained versions and keep complete slices Full.
	 */
	public function remove(Record $record, bool $rememberDeletion = false): void
	{
		$this->assertUnlocked();
		$key = $record->getKey();
		if ($key === null || $this->isDeleted($record)) {
			return;
		}

		$current = $this->find($key);
		if ($rememberDeletion) {
			$this->state->deleted[$current?->getKey() ?? $key] = true;
		}
		if ($current === null) {
			return;
		}

		$row = $key->getHash();
		$collectionId = $this->collectionId($record->collection);
		if (! $rememberDeletion) {
			foreach ($this->state->secondaryKeysByRow[$collectionId][$row] ?? [] as $spec => $encoded) {
				if (($this->state->sliceCoverage[$collectionId][$spec][$encoded] ?? null) === RelationCoverage::Full) {
					$this->setCoverage($collectionId, $spec, $encoded, RelationCoverage::Unknown);
				}
			}
		}

		$this->deindex($current, $row);
		unset($this->state->records[$collectionId][$row], $this->state->unconfirmed[$current->getIdentity()]);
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
					$members[$member->getIdentity()] = $member;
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

		if ($this->isDeleted($source)) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}
		$source = $this->getCurrent($source);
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
			$target = $this->state->uniqueIndexes[$this->collectionId($link->target)][$slice->getSpec()][$slice->getEncodedValues()] ?? null;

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
		$previous = $this->state->sliceCoverage[$id][$spec][$tuple] ?? RelationCoverage::Unknown;
		if ($previous === $coverage) {
			return;
		}
		if ($coverage === RelationCoverage::Unknown) {
			unset($this->state->sliceCoverage[$id][$spec][$tuple]);
		} else {
			$this->state->sliceCoverage[$id][$spec][$tuple] = $coverage;
		}
	}

	/** @internal */
	public function readCoverage(RecordSlice $slice): RelationCoverage
	{
		$collection = $slice->getCollection();
		$spec = $this->ensureIndex($collection, $slice->getFields());
		$encoded = $slice->getEncodedValues();
		$collectionId = $this->collectionId($collection);

		$explicit = $this->state->sliceCoverage[$collectionId][$spec][$encoded] ?? null;
		if ($explicit === RelationCoverage::Full || $explicit === RelationCoverage::Partial) {
			return $explicit;
		}

		if (($this->state->secondaryIndexes[$collectionId][$spec][$encoded] ?? []) !== []) {
			return RelationCoverage::Partial;
		}

		return RelationCoverage::Unknown;
	}

	/**
	 * @return list<list<string>> Fields of every secondary index currently maintained for this collection.
	 */
	public function getIndexedFields(CollectionInterface $collection): array
	{
		return array_values($this->state->declaredIndexes[$this->collectionId($collection)] ?? []);
	}

	/** Invalidate slice coverage for a collection after an arbitrary collective write. */
	public function invalidateCollection(CollectionInterface $collection): void
	{
		$this->assertUnlocked();
		$id = $this->collectionId($collection);
		unset($this->state->sliceCoverage[$id]);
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
		if (isset($this->state->declaredIndexes[$collectionId][$spec])) {
			return $spec;
		}

		$this->state->declaredIndexes[$collectionId][$spec] = $fields;

		// Backfill every record already hydrated in this collection so the index is complete.
		foreach ($this->state->records[$collectionId] ?? [] as $record) {
			$row = $record->getKey()->getHash();
			$tuple = $record->getScalarTuple($fields);
			if ($tuple === null) {
				continue;
			}
			$encoded = KeyTuple::encode($tuple);
			$position = $this->state->positions[$collectionId][$row];
			$this->state->secondaryIndexes[$collectionId][$spec][$encoded][$position] = $record->getKey();
			$this->state->secondaryKeysByRow[$collectionId][$row][$spec] = $encoded;
		}

		return $spec;
	}

	private function seedDeclaredIndexes(CollectionInterface $collection): void
	{
		$collectionId = $this->collectionId($collection);
		if (isset($this->state->seededIndexes[$collectionId])) {
			return;
		}
		$this->state->seededIndexes[$collectionId] = true;
		$this->state->declaredIndexes[$collectionId] ??= [];
		foreach ($collection->getIndexes() as $idx) {
			$fields = self::canonicalFields($idx['fields']);
			$this->state->declaredIndexes[$collectionId][KeyTuple::encodeSpec($fields)] = $fields;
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

	/**
	 * @param array<string, mixed> $confirmedFields
	 * @param array<int, array<string, Record>>|null $stagedRecords
	 * @param array<int, array<string, array<string, ?Key>>>|null $stagedUnique
	 * @return array{Record, array<string, string>}
	 */
	private function resolveIngest(
		CollectionInterface $collection,
		array $confirmedFields,
		?Record $targetRecord,
		?array $stagedRecords = null,
		?array $stagedUnique = null,
	): array {
		if ($targetRecord !== null && $targetRecord->collection !== $collection) {
			throw new LogicException('Target record belongs to another collection.');
		}
		// Completing a partial key can reveal a newer managed row. Only the
		// fields confirmed by this call may override that row.
		if ($targetRecord !== null && ! $targetRecord->hasKey() && $collection->hasPrimaryKey()) {
			$targetRecord = $targetRecord->withValues($confirmedFields);
		}
		$target = null;
		if ($targetRecord !== null) {
			if ($this->isDeleted($targetRecord)) {
				throw new LogicException("Cannot ingest into a deleted Record on '{$collection->getName()}'.");
			}
			$key = $targetRecord->getKey();
			if ($key !== null) {
				$target = $stagedRecords[spl_object_id($collection)][$key->getHash()] ?? $this->find($key) ?? $targetRecord;
			} else {
				$target = $targetRecord;
			}
		}
		$matched = $this->findByAnyUniqueKey($collection, self::uniqueEntries($collection, $confirmedFields), $stagedRecords, $stagedUnique);
		if ($target !== null && $matched !== null && $target->getIdentity() !== $matched->getIdentity()) {
			throw new RuntimeException("Identity collision on '{$collection->getName()}': confirmed row matches a different managed Record.");
		}

		$record = ($matched ?? $target)?->withValues($confirmedFields) ?? new Record($collection, initialFields: $confirmedFields);
		$uniqueEntries = $record->hasKey() ? self::uniqueEntries($collection, $record->getFields()) : [];
		if ($record->hasKey()) {
			$this->validateUniqueEntries($record, $uniqueEntries, $stagedUnique);
		}

		return [$record, $uniqueEntries];
	}

	/** @param array<int, array<string, array<string, ?Key>>>|null $stagedUnique */
	private function lookupUnique(int $collectionId, string $spec, string $encoded, ?array $stagedUnique): ?Key
	{
		if ($stagedUnique !== null && isset($stagedUnique[$collectionId][$spec]) && array_key_exists($encoded, $stagedUnique[$collectionId][$spec])) {
			return $stagedUnique[$collectionId][$spec][$encoded];
		}

		return $this->state->uniqueIndexes[$collectionId][$spec][$encoded] ?? null;
	}

	/**
	 * @param array<string, string> $entries
	 * @param array<int, array<string, array<string, ?Key>>>|null $stagedUnique
	 */
	private function validateUniqueEntries(Record $record, array $entries, ?array $stagedUnique = null): void
	{
		$id = spl_object_id($record->collection);
		foreach ($entries as $spec => $encoded) {
			$existing = $this->lookupUnique($id, $spec, $encoded, $stagedUnique);
			if ($existing !== null && ! $existing->equals($record->getKey())) {
				$fields = str_replace("\0", ', ', $spec);

				throw new RuntimeException("Unique key violation in RecordStore on '{$record->collection->getName()}' ({$fields}).");
			}
		}
	}

	/**
	 * @param array<string, string> $entries
	 * @param array<int, array<string, Record>>|null $stagedRecords
	 * @param array<int, array<string, array<string, ?Key>>>|null $stagedUnique
	 */
	private function findByAnyUniqueKey(
		CollectionInterface $collection,
		array $entries,
		?array $stagedRecords = null,
		?array $stagedUnique = null,
	): ?Record {
		$found = null;
		$id = spl_object_id($collection);
		foreach ($entries as $spec => $encoded) {
			$candidate = $this->lookupUnique($id, $spec, $encoded, $stagedUnique);
			if ($candidate !== null) {
				if ($found !== null && ! $found->equals($candidate)) {
					throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
				}
				$found = $candidate;
			}
		}

		return $found === null ? null : ($stagedRecords[$id][$found->getHash()] ?? $this->find($found));
	}

	private function index(Record $record): void
	{
		$col = $record->collection;
		$collectionId = $this->collectionId($col);
		$key = $record->getKey() ?? throw new LogicException('Only identified rows can enter RecordStore.');
		$row = $key->getHash();
		$uniqueEntries = self::uniqueEntries($col, $record->getFields());
		$this->validateUniqueEntries($record, $uniqueEntries);
		// A changed tuple keeps its place in the collection.
		$position = $this->state->positions[$collectionId][$row] ?? $this->state->nextPosition++;
		$this->deindex($record, $row);
		$this->writeIndex($record, $uniqueEntries, $position);
	}

	/** @param array<string, string> $uniqueEntries */
	private function writeIndex(Record $record, array $uniqueEntries, int $position): void
	{
		$col = $record->collection;
		$collectionId = $this->collectionId($col);
		$key = $record->getKey() ?? throw new LogicException('Only identified rows can enter RecordStore.');
		$row = $key->getHash();
		$this->state->records[$collectionId][$row] = $record;
		$this->seedDeclaredIndexes($col);

		foreach ($uniqueEntries as $spec => $encoded) {
			$this->state->uniqueIndexes[$collectionId][$spec][$encoded] = $key;
		}

		$secondaryEntries = [];
		foreach ($this->state->declaredIndexes[$collectionId] as $spec => $idxCols) {
			$tuple = $record->getScalarTuple($idxCols);
			if ($tuple === null) {
				continue;
			}
			$encoded = KeyTuple::encode($tuple);
			$last = array_key_last($this->state->secondaryIndexes[$collectionId][$spec][$encoded] ?? []);
			if ($last !== null && $last > $position) {
				$this->state->unorderedSlices[$collectionId][$spec][$encoded] = true;
			}
			$this->state->secondaryIndexes[$collectionId][$spec][$encoded][$position] = $key;
			$secondaryEntries[$spec] = $encoded;
		}

		$this->state->positions[$collectionId][$row] = $position;
		$this->state->uniqueKeysByRow[$collectionId][$row] = $uniqueEntries;
		if ($secondaryEntries !== []) {
			$this->state->secondaryKeysByRow[$collectionId][$row] = $secondaryEntries;
		}
	}

	private function deindex(Record $record, string $row): void
	{
		$collectionId = $this->collectionId($record->collection);
		if (! isset($this->state->positions[$collectionId][$row])) {
			return;
		}

		foreach ($this->state->uniqueKeysByRow[$collectionId][$row] as $spec => $encoded) {
			if (($this->state->uniqueIndexes[$collectionId][$spec][$encoded] ?? null)?->equals($record->getKey())) {
				unset($this->state->uniqueIndexes[$collectionId][$spec][$encoded]);
			}
		}

		foreach ($this->state->secondaryKeysByRow[$collectionId][$row] ?? [] as $spec => $encoded) {
			unset($this->state->secondaryIndexes[$collectionId][$spec][$encoded][$this->state->positions[$collectionId][$row]]);
			if (($this->state->secondaryIndexes[$collectionId][$spec][$encoded] ?? []) === []) {
				unset($this->state->secondaryIndexes[$collectionId][$spec][$encoded]);
				unset($this->state->unorderedSlices[$collectionId][$spec][$encoded]);
			}
		}

		unset($this->state->positions[$collectionId][$row], $this->state->uniqueKeysByRow[$collectionId][$row], $this->state->secondaryKeysByRow[$collectionId][$row]);
	}
}
