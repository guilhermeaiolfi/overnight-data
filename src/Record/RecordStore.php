<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_combine;
use function array_diff;
use function array_key_last;
use function array_values;
use Closure;
use function count;
use function implode;
use function is_int;
use function ksort;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Key;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use RuntimeException;
use function spl_object_id;
use function strlen;
use Throwable;

/**
 * Memória relacional confirmada por sessão: única dona da identidade de Record
 * (por PK e chaves únicas declaradas na CollectionInterface), índices secundários sob demanda e cobertura por fatia.
 * Zero conhecimento de tipos de relação, junções ou DTOs.
 */
final class RecordStore implements RecordIndexInterface
{
	/** @var array<int, CollectionInterface> Keep indexed collections alive even for empty slices. */
	private array $collections = [];

	/** @var array<int, array<int, Record>> collectionId => oid => Record */
	private array $records = [];

	/** @var array<int, array<string, array<string, Record>>> collectionId => uniqueSpec => encodedTuple => Record */
	private array $uniqueIndexes = [];

	/** @var array<int, array<string, list<string>>> collectionId => indexSpec => fields (mantidos e completos) */
	private array $declaredIndexes = [];

	/** @var array<int, array<string, array<string, array<int, Record>>>> collectionId => indexSpec => encodedTuple => position => Record */
	private array $secondaryIndexes = [];

	/** @var array<int, array<string, array<string, true>>> Slices with out-of-order insertions. */
	private array $unorderedSlices = [];

	private int $nextPosition = 0;

	/** @var array<int, array<string, array<string, RelationCoverage>>> collectionId => indexSpec => encodedTuple => coverage */
	private array $sliceCoverage = [];

	/** @var array<int, int> Positions survive changes to indexed tuples. */
	private array $positions = [];

	/** @var array<int, array<string, string>> Reverse indexes for removing a record's previous tuples. */
	private array $uniqueKeysByOid = [];

	/** @var array<int, array<string, string>> */
	private array $secondaryKeysByOid = [];

	private ?RecordStoreJournal $journal = null;

	/** @var ?Closure(Key): void */
	private ?Closure $checkUnpublishedIdentity = null;

	/**
	 * @internal Restricts read publication until the flush discards or publishes its writes.
	 *
	 * @param Closure(Key): void $checkIdentity
	 * @return Closure(): void Releases the restriction.
	 */
	public function isolateUnpublishedWrites(Closure $checkIdentity): Closure
	{
		$this->assertCanPublishRead();
		$this->assertCanFlush();
		$this->checkUnpublishedIdentity = $checkIdentity;

		return function (): void {
			$this->checkUnpublishedIdentity = null;
		};
	}

	/** @internal */
	public function assertCanFlush(): void
	{
		if ($this->journal !== null) {
			throw new LogicException('Cannot flush during an atomic record operation.');
		}
	}

	/** @internal */
	public function assertCanPublishRead(): void
	{
		if ($this->checkUnpublishedIdentity !== null) {
			throw new LogicException('Cannot publish reads to the Session while flush writes are unpublished.');
		}
	}

	/** @internal */
	public function bind(Record $record, object $context, ?array $entry): void
	{
		$this->journal?->rememberContext($record, $context);
		$record->setContext($context, $entry);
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
		$this->assertCanPublishRead();
		$parent = $this->journal;
		$collections = $this->collections;
		$indexes = $this->declaredIndexes;
		$scope = $this->journal = new RecordStoreJournal();

		try {
			$result = $operation();
			$parent?->absorb($scope);

			return $result;
		} catch (Throwable $error) {
			$scope->rollback($this->records);
			$this->collections = $collections;
			$this->declaredIndexes = $indexes;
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
		$this->positions = $this->uniqueKeysByOid = $this->secondaryKeysByOid = [];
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
	public function observe(RecordRead $read, CollectionInterface $collection, array $fields): Record
	{
		return $this->ingestRow($collection, $fields, null, $read);
	}

	/** @internal */
	public function contains(Record $record): bool
	{
		return isset($this->records[spl_object_id($record->collection)][spl_object_id($record)]);
	}

	/** @internal Reconcile the exact members of one branch after correlation. */
	public function reconcileRead(CollectionInterface $collection, array $members, array $slices): void
	{
		$seen = [];
		foreach ($members as $member) {
			$seen[spl_object_id($member)] = true;
		}
		foreach ($slices as $slice) {
			['fields' => $fields, 'values' => $values, 'coverage' => $coverage] = $slice;
			if ($coverage === RelationCoverage::Full) {
				foreach ($this->findBy($collection, $fields, $values) as $record) {
					if (isset($seen[spl_object_id($record)])) {
						continue;
					}
					$this->journal?->remember($record);
					// A tupla antiga deixou de fazer parte do recorte. Não inferir DELETE.
					if ($collection->hasPrimaryKey() && array_diff(
						self::canonicalFields($collection, $fields),
						self::canonicalFields($collection, $collection->getPrimaryKey()),
					) === []) {
						$this->evict($record);
					} else {
						$record->forgetFields($fields);
						$this->index($record);
					}
				}
			} elseif ($this->coverage($collection, $fields, $values) === RelationCoverage::Full) {
				// Uma projeção parcial não substitui o conhecimento completo anterior.
				continue;
			}
			$this->markCoverage($collection, $fields, $values, $coverage);
		}
	}

	/** Obtém ou cria o Record canônico para uma Key confirmada (em campos físicas). */
	public function identify(Key $key): Record
	{
		Record::assertSupportedKey($key);
		$collection = $key->getCollection();
		if ($this->checkUnpublishedIdentity !== null) {
			$record = $this->find($key);
			if ($record !== null) {
				return $record;
			}
			($this->checkUnpublishedIdentity)($key);
		}

		return $this->ingestRow($collection, $key->getValues(), null);
	}

	/** Consulta Record já identificado por Key sem criar novo. */
	public function find(Key $key): ?Record
	{
		Record::assertSupportedKey($key);

		return $this->findMatchingUnique($key->getCollection(), $key->getValues());
	}

	/**
	 * Ingere uma linha confirmada (leitura ou publicação pós-commit).
	 * Unifica por PK ou qualquer uniqueKey declarada; nunca funde quando nenhuma chave única casa.
	 * Preserva campos omitidos (ausente !== null).
	 *
	 * @param array<string, mixed> $confirmedFields
	 */
	public function ingest(CollectionInterface $collection, array $confirmedFields, ?Record $targetRecord = null): Record
	{
		if ($this->checkUnpublishedIdentity !== null) {
			// Attaching a projection to known values must not publish or replace a record.
			$record = $targetRecord ?? $this->findMatchingUnique($collection, $confirmedFields);
			if ($record === null || ! isset($this->records[$this->collectionId($collection)][spl_object_id($record)])) {
				throw new LogicException('Cannot attach a new row to the Session while flush writes are unpublished.');
			}
			foreach ($confirmedFields as $field => $value) {
				if (! $record->has($field) || $record->get($field) !== $value) {
					throw new LogicException('Only values already confirmed in the Session can be attached while flush writes are unpublished.');
				}
			}

			return $record;
		}

		return $this->ingestRow($collection, $confirmedFields, $targetRecord);
	}

	/** @param array<string, mixed> $confirmedFields */
	private function ingestRow(CollectionInterface $collection, array $confirmedFields, ?Record $targetRecord, ?RecordRead $read = null): Record
	{
		if ($targetRecord !== null && $targetRecord->collection !== $collection) {
			throw new LogicException('Target record belongs to another collection.');
		}
		$expanded = expandFieldAliases($collection, $confirmedFields);
		$this->seedDeclaredIndexes($collection);
		$keys = self::uniqueEntries($collection, $expanded);
		$matched = $this->findByAnyUniqueKey($collection, $keys);

		if ($targetRecord !== null && $matched !== null && $matched !== $targetRecord) {
			throw new RuntimeException("Identity collision on '{$collection->getName()}': confirmed row matches a different managed Record.");
		}

		$record = $matched ?? $targetRecord ?? new Record($collection);
		$previousState = $record->sharedState();
		$candidate = $record->prepareExpandedValues($expanded);
		$stateChanged = $candidate !== $previousState;
		$needsIndex = $stateChanged || ! $this->contains($record);

		// The initial lookup checked every supplied tuple. Only a merge can complete another one.
		if ($needsIndex && $previousState->fields !== []) {
			$keys = self::uniqueEntries($collection, $candidate->fields);
			$this->validateUniqueEntries($record, $keys);
		}

		$read?->check($record, $expanded);
		if ($stateChanged) {
			$this->journal?->remember($record);
			$record->installState($candidate);
		}
		if ($needsIndex) {
			$this->index($record, $keys);
		}

		return $record;
	}

	/**
	 * Retira um Record da memória e de todos os índices SEM marcá-lo excluído
	 * (por desconhecimento: rebaixa cobertura Full das fatias afetadas, preservando demais fatias).
	 */
	public function evict(Record $record): void
	{
		$this->assertCanPublishRead();
		$this->detach($record, downgradeFullSlices: true);
	}

	/**
	 * Remove um Record confirmadamente excluído da memória e de todos os índices, marcando isDeleted().
	 * Como a remoção foi confirmada no banco, fatias Full permanecem Full (inclusive se ficarem vazias).
	 */
	public function remove(Record $record): void
	{
		$this->assertCanPublishRead();
		$this->journal?->remember($record);
		$this->detach($record, downgradeFullSlices: false);
		$record->markDeleted();
	}

	private function detach(Record $record, bool $downgradeFullSlices): void
	{
		$oid = spl_object_id($record);
		$collectionId = $this->collectionId($record->collection);
		if ($downgradeFullSlices) {
			foreach ($this->secondaryKeysByOid[$oid] ?? [] as $spec => $encoded) {
				if (($this->sliceCoverage[$collectionId][$spec][$encoded] ?? null) === RelationCoverage::Full) {
					$this->setCoverage($collectionId, $spec, $encoded, RelationCoverage::Unknown);
				}
			}
		}

		// Only a removal needs the previous membership order. Appends undo individually.
		$this->journal?->beforeRemoval($collectionId, $this->records[$collectionId] ?? [], function (array $rows) use ($collectionId): void {
			$this->records[$collectionId] = $rows;
		});
		$this->deindex($record);
		unset($this->records[$collectionId][$oid]);
	}

	/**
	 * Busca Record gerenciado por qualquer uniqueKey declarada presente em $fieldMap (independente da ordem das campos).
	 *
	 * @param array<string, mixed> $fieldMap
	 */
	public function findMatchingUnique(CollectionInterface $collection, array $fieldMap): ?Record
	{
		return $this->findByAnyUniqueKey($collection, self::uniqueEntries($collection, expandFieldAliases($collection, $fieldMap)));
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
					$members[spl_object_id($member)] = $member;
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

		$left = $link->keys->getLeftFields();
		$right = $link->keys->getRightFields();
		$tuple = $source->scalarTuple($left);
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

		if ($link->referenceSide === ReferenceSide::SOURCE && $link->cardinality->isSingle()) {
			$values = null;
			foreach ($link->target->getUniqueKeys() as $key) {
				if (count($key) !== count($right)) {
					continue;
				}
				$ordered = $tuple;
				if ($right !== $key) {
					$values ??= expandFieldAliases($link->target, array_combine($right, $tuple));
					$ordered = extractKeyTuple($key, $values);
					if ($ordered === null) {
						continue;
					}
				}
				$target = $this->findUnique($link->target, $key, $ordered);

				return $target === null
					? ['members' => [], 'coverage' => RelationCoverage::Partial]
					: ['members' => [$target], 'coverage' => RelationCoverage::Full];
			}
		}

		$members = $this->findBy($link->target, $right, $tuple);
		if ($link->cardinality->isSingle() && count($members) > 1) {
			throw new RuntimeException("Singular link from '{$link->source->getName()}' to '{$link->target->getName()}' has more than one target.");
		}

		return ['members' => $members, 'coverage' => $this->coverage($link->target, $right, $tuple)];
	}

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function findUnique(CollectionInterface $collection, array $fields, array $values): ?Record
	{
		$spec = self::fieldSpec($collection, $fields);
		$encoded = self::encodeTuple($values);

		return $this->uniqueIndexes[$this->collectionId($collection)][$spec][$encoded] ?? null;
	}

	/**
	 * Busca registros por tupla exata de campos.
	 * Se o índice ainda não existir no store, ele é construído sob demanda incluindo todas as linhas já presentes
	 * (evitando resultados vazios quando uma linha foi hidratada antes da consulta do índice).
	 *
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 * @return list<Record>
	 */
	public function findBy(CollectionInterface $collection, array $fields, array $values): array
	{
		$spec = $this->ensureIndex($collection, $fields);
		$encoded = self::encodeTuple($values);

		$id = $this->collectionId($collection);
		if (isset($this->unorderedSlices[$id][$spec][$encoded])) {
			ksort($this->secondaryIndexes[$id][$spec][$encoded], SORT_NUMERIC);
			unset($this->unorderedSlices[$id][$spec][$encoded]);
		}

		return array_values($this->secondaryIndexes[$id][$spec][$encoded] ?? []);
	}

	/**
	 * Registra cobertura explícita (Full ou Partial, inclusive vazia) ou limpa para Unknown.
	 *
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function markCoverage(
		CollectionInterface $collection,
		array $fields,
		array $values,
		RelationCoverage $coverage,
	): void {
		$this->assertCanPublishRead();
		$spec = $this->ensureIndex($collection, $fields);
		$encoded = self::encodeTuple($values);

		$this->setCoverage($this->collectionId($collection), $spec, $encoded, $coverage);
	}

	private function setCoverage(int $id, string $spec, string $tuple, RelationCoverage $coverage): void
	{
		$previous = $this->sliceCoverage[$id][$spec][$tuple] ?? RelationCoverage::Unknown;
		if ($previous === $coverage) {
			return;
		}
		$this->journal?->beforeCoverageChange($id, $spec, $tuple, function () use ($id, $spec, $tuple, $previous): void {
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

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function coverage(CollectionInterface $collection, array $fields, array $values): RelationCoverage
	{
		$spec = $this->ensureIndex($collection, $fields);
		$encoded = self::encodeTuple($values);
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
	 * @return list<list<string>> Campos de todos os índices secundários atualmente mantidos pelo store para esta coleção.
	 */
	public function indexedFieldsOf(CollectionInterface $collection): array
	{
		return array_values($this->declaredIndexes[$this->collectionId($collection)] ?? []);
	}

	/** Invalida cobertura de fatias da coleção após escrita coletiva arbitrária. */
	public function invalidateCollection(CollectionInterface $collection): void
	{
		$this->assertCanPublishRead();
		$id = $this->collectionId($collection);
		if ($this->journal !== null && isset($this->sliceCoverage[$id])) {
			$previous = $this->sliceCoverage[$id];
			$this->journal->beforeInvalidation($id, function () use ($id, $previous): void {
				$this->sliceCoverage[$id] = $previous;
			});
		}
		unset($this->sliceCoverage[$id]);
	}

	public function countCollection(CollectionInterface $collection): int
	{
		return count($this->records[$this->collectionId($collection)] ?? []);
	}

	/** @return list<Record> */
	public function recordsOf(CollectionInterface $collection): array
	{
		return array_values($this->records[$this->collectionId($collection)] ?? []);
	}

	/**
	 * Garante que o índice secundário existe e está completo para todas as linhas já presentes na coleção.
	 *
	 * @param list<string> $fields
	 */
	private function ensureIndex(CollectionInterface $collection, array $fields): string
	{
		$collectionId = $this->collectionId($collection);
		$spec = self::fieldSpec($collection, $fields);
		if (isset($this->declaredIndexes[$collectionId][$spec])) {
			return $spec;
		}

		$this->declaredIndexes[$collectionId][$spec] = array_values($fields);

		// Backfill de todos os registros já hidratados nesta coleção para que o índice esteja 100% completo.
		foreach ($this->records[$collectionId] ?? [] as $oid => $record) {
			$tuple = $record->scalarTuple($fields);
			if ($tuple === null) {
				continue;
			}
			$encoded = self::encodeTuple($tuple);
			$position = $this->positions[$oid];
			$this->secondaryIndexes[$collectionId][$spec][$encoded][$position] = $record;
			$this->secondaryKeysByOid[$oid][$spec] = $encoded;
		}

		return $spec;
	}

	/** @param list<string> $fields */
	private static function fieldSpec(CollectionInterface $collection, array $fields): string
	{
		return specKey(self::canonicalFields($collection, $fields));
	}

	/**
	 * @param list<string> $fields
	 * @return list<string>
	 */
	private static function canonicalFields(CollectionInterface $collection, array $fields): array
	{
		$aliases = $collection->getFieldAliases();
		if ($aliases !== []) {
			foreach ($fields as $i => $name) {
				$fields[$i] = $aliases[$name][0] ?? $name;
			}
		}

		return $fields;
	}

	private function seedDeclaredIndexes(CollectionInterface $collection): void
	{
		$collectionId = $this->collectionId($collection);
		if (isset($this->declaredIndexes[$collectionId])) {
			return;
		}
		$this->declaredIndexes[$collectionId] = [];
		foreach ($collection->getIndexes() as $idx) {
			$fields = $idx['fields'];
			$this->declaredIndexes[$collectionId][self::fieldSpec($collection, $fields)] = $fields;
		}
	}

	/** @return array<string, string> Canonical key specification to encoded tuple. */
	private static function uniqueEntries(CollectionInterface $collection, array $fields): array
	{
		$entries = [];
		foreach ($collection->getUniqueKeys() as $key) {
			$tuple = extractKeyTuple($key, $fields);
			if ($tuple !== null) {
				$entries[self::fieldSpec($collection, $key)] = self::encodeTuple($tuple);
			}
		}

		return $entries;
	}

	private function validateUniqueEntries(Record $record, array $entries): void
	{
		$id = spl_object_id($record->collection);
		foreach ($entries as $spec => $encoded) {
			$existing = $this->uniqueIndexes[$id][$spec][$encoded] ?? null;
			if ($existing !== null && $existing !== $record) {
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
				if ($found !== null && $found !== $candidate) {
					throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
				}
				$found = $candidate;
			}
		}

		return $found;
	}

	private function index(Record $record, ?array $uniqueEntries = null): void
	{
		$col = $record->collection;
		$collectionId = $this->collectionId($col);
		$oid = spl_object_id($record);
		if ($uniqueEntries === null) {
			$uniqueEntries = self::uniqueEntries($col, $record->fields());
			$this->validateUniqueEntries($record, $uniqueEntries);
		}
		// A changed tuple keeps its place in the collection. Rebuilds visit records in that same order.
		$position = $this->positions[$oid] ?? $this->nextPosition++;
		$this->deindex($record);
		if (! isset($this->records[$collectionId][$oid])) {
			$this->journal?->beforeAppend($oid, $collectionId);
			$this->records[$collectionId][$oid] = $record;
		}
		$this->seedDeclaredIndexes($col);

		foreach ($uniqueEntries as $spec => $encoded) {
			$this->uniqueIndexes[$collectionId][$spec][$encoded] = $record;
		}

		$secondaryEntries = [];
		foreach ($this->declaredIndexes[$collectionId] as $spec => $idxCols) {
			$tuple = $record->scalarTuple($idxCols);
			if ($tuple === null) {
				continue;
			}
			$encoded = self::encodeTuple($tuple);
			$last = array_key_last($this->secondaryIndexes[$collectionId][$spec][$encoded] ?? []);
			if ($last !== null && $last > $position) {
				$this->unorderedSlices[$collectionId][$spec][$encoded] = true;
			}
			$this->secondaryIndexes[$collectionId][$spec][$encoded][$position] = $record;
			$secondaryEntries[$spec] = $encoded;
		}

		$this->positions[$oid] = $position;
		$this->uniqueKeysByOid[$oid] = $uniqueEntries;
		if ($secondaryEntries !== []) {
			$this->secondaryKeysByOid[$oid] = $secondaryEntries;
		}
	}

	private function deindex(Record $record): void
	{
		$oid = spl_object_id($record);
		if (! isset($this->positions[$oid])) {
			return;
		}

		$collectionId = $this->collectionId($record->collection);
		foreach ($this->uniqueKeysByOid[$oid] as $spec => $encoded) {
			if (($this->uniqueIndexes[$collectionId][$spec][$encoded] ?? null) === $record) {
				unset($this->uniqueIndexes[$collectionId][$spec][$encoded]);
			}
		}

		foreach ($this->secondaryKeysByOid[$oid] ?? [] as $spec => $encoded) {
			unset($this->secondaryIndexes[$collectionId][$spec][$encoded][$this->positions[$oid]]);
			if (($this->secondaryIndexes[$collectionId][$spec][$encoded] ?? []) === []) {
				unset($this->secondaryIndexes[$collectionId][$spec][$encoded]);
				unset($this->unorderedSlices[$collectionId][$spec][$encoded]);
			}
		}

		unset($this->positions[$oid], $this->uniqueKeysByOid[$oid], $this->secondaryKeysByOid[$oid]);
	}

	/** @param list<int|string> $values */
	public static function encodeTuple(array $values): string
	{
		$parts = [];
		foreach ($values as $v) {
			$parts[] = is_int($v) ? 'i:' . $v : 's:' . strlen($v) . ':' . $v;
		}

		return implode('|', $parts);
	}
}
