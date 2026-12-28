<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use function array_chunk;
use function array_fill_keys;
use function array_intersect;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_replace;
use function count;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use LogicException;
use function max;
use function min;
use ON\Data\Database\WriteReadback;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\StagedRecordStateInterface;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Query\Condition\ConditionTag;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use function ON\Data\Record\specKey;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Database\Database;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ComparisonOperator;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\LiteralExpr;
use RuntimeException;
use function spl_object_id;

/** @internal Matches write effects to records and holds them until the attempt commits. */
final class RecordPublication implements StagedRecordStateInterface
{
	/** @var array<int, array<string, mixed>> */
	private array $workingValues = [];

	/** @var array<int, array<string, mixed>> */
	private array $observedFields = [];

	/** @var array<int, 'removed'|'evicted'> */
	private array $stagedStatus = [];

	/** @var array<int, true> */
	private array $createdInAttempt = [];

	/** @var array<int, array<int, Record>> */
	private array $stagedAliveByCollection = [];

	/** @var array<int, array<int, Record>> */
	private array $evictedByCollection = [];

	/** @var array<int, true> */
	private array $invalidatedCollections = [];

	/** @var array<int, array<string, array<string, true>>> */
	private array $invalidatedSlices = [];

	/**
	 * @var list<
	 *     array{type: 'ingest', record: Record, values: array<string, mixed>}
	 *     |array{type: 'remove'|'evict', record: Record}
	 *     |array{type: 'invalidate_collection', col: CollectionInterface}
	 *     |array{type: 'invalidate_slice', col: CollectionInterface, sliceCols: list<string>, sliceVals: list<int|string>}
	 * >
	 */
	private array $effects = [];

	/** @var array<string, array<int, Record>> */
	private array $stagedRecords = [];
	private int $indexedEffectCount = 0;

	private readonly ?RecordStore $memory;

	public function __construct(
		private readonly Database $database,
		private readonly Attempt $attempt,
		private readonly StorageValues $storage,
	) {
		$this->memory = $attempt->records();
	}

	public function stagedFields(Record $record): ?array
	{
		return $this->workingValues[spl_object_id($record)] ?? null;
	}

	public function isRemoved(Record $record): bool
	{
		return ($this->stagedStatus[spl_object_id($record)] ?? null) === 'removed';
	}

	public function isEvicted(Record $record): bool
	{
		return ($this->stagedStatus[spl_object_id($record)] ?? null) === 'evicted';
	}

	public function isCreated(Record $record): bool
	{
		return isset($this->createdInAttempt[spl_object_id($record)]);
	}

	public function stagedAliveRecords(CollectionInterface $collection): array
	{
		return array_values($this->stagedAliveByCollection[spl_object_id($collection)] ?? []);
	}

	public function isSliceInvalidated(CollectionInterface $collection, array $fields, array $values): bool
	{
		$colId = spl_object_id($collection);
		if (isset($this->invalidatedCollections[$colId])) {
			return true;
		}
		$spec = specKey($fields);
		$encoded = RecordStore::encodeTuple($values);
		if (isset($this->invalidatedSlices[$colId][$spec][$encoded])) {
			return true;
		}
		foreach ($this->evictedByCollection[$colId] ?? [] as $evicted) {
			$tuple = extractKeyTuple($fields, $evicted->fields());
			if ($tuple !== null && RecordStore::encodeTuple($tuple) === $encoded) {
				return true;
			}
		}

		return false;
	}

	public function isCollectionInvalidated(CollectionInterface $collection): bool
	{
		return isset($this->invalidatedCollections[spl_object_id($collection)]);
	}

	/** Prevents a hook from claiming an identity needed by an unpublished write. */
	public function assertIdentityAvailable(Key $identity): void
	{
		$collection = $identity->getCollection();
		foreach ($collection->getUniqueKeys() as $key) {
			$tuple = extractKeyTuple($key, $identity->getValues());
			if ($tuple === null) {
				continue;
			}
			foreach ($this->effects as $effect) {
				if ($effect['type'] === 'ingest' && $effect['record']->collection === $collection
					&& extractKeyTuple($key, $effect['values'] + $effect['record']->fields()) === $tuple) {
					throw new LogicException("Identity on '{$collection->getName()}' belongs to an unpublished flush write.");
				}
			}
		}
	}

	/** @param array<string, mixed> $values Existing row recovered after a conflict. */
	public function stageExisting(Record $provisional, array $values): void
	{
		$collection = $provisional->collection;
		$key = collectionPrimaryKey($collection);
		$tuple = $key === [] ? null : extractKeyTuple($key, $values);
		$known = $tuple === null ? null : $this->attempt->view()->findUnique($collection, $key, $tuple);
		if ($known !== null) {
			// Commands may still reference the provisional record until publication.
			$oid = spl_object_id($provisional);
			$this->workingValues[$oid] = $values;
			$this->observedFields[$oid] = $values;
			$this->stageInsert($known, $values);

			return;
		}

		$this->stageInsert($provisional, $values);
	}

	/** @param array<string, mixed> $values */
	public function stageInsert(Record $record, array $values): void
	{
		$collection = $record->collection;
		foreach ($collection->getUniqueKeys() as $key) {
			$tuple = extractKeyTuple($key, $values);
			if ($tuple === null) {
				continue;
			}
			$existing = $this->attempt->view()->findUnique($collection, $key, $tuple);
			if ($existing !== null && $existing !== $record) {
				throw new RuntimeException(
					"Identity collision on '{$collection->getName()}': inserted key already exists in RecordStore for another Record.",
				);
			}
		}

		$oid = spl_object_id($record);
		$colId = spl_object_id($collection);
		unset($this->stagedStatus[$oid], $this->evictedByCollection[$colId][$oid]);
		if (! ($this->memory?->contains($record) ?? false)) {
			$this->createdInAttempt[$oid] = true;
		}
		$this->workingValues[$oid] = $values;
		$this->observedFields[$oid] = $values;
		$this->stagedAliveByCollection[$colId][$oid] = $record;
		$this->effects[] = ['type' => 'ingest', 'record' => $record, 'values' => $values];
	}

	/** @param array<string, mixed> $values */
	public function stageUpdate(Record $record, array $values): void
	{
		$oid = spl_object_id($record);
		$colId = spl_object_id($record->collection);
		unset($this->stagedStatus[$oid], $this->evictedByCollection[$colId][$oid]);
		$this->workingValues[$oid] = array_replace($this->workingValues[$oid] ?? $record->fields(), $values);
		$this->observedFields[$oid] = array_replace($this->observedFields[$oid] ?? [], $values);
		$this->stagedAliveByCollection[$colId][$oid] = $record;
		$this->effects[] = ['type' => 'ingest', 'record' => $record, 'values' => $values];
	}

	/** @return array<int, Record> */
	public function bulkCandidates(CollectionInterface $collection, ConditionList $conditions): array
	{
		if ($this->memory === null) {
			return [];
		}

		return $this->collectCandidates($this->memory, $collection, $this->extractCorrelationSlice($collection, $conditions));
	}

	/**
	 * @param list<string> $updatedFields
	 * @param list<Record> $matched
	 * @param list<Record> $unidentifiable
	 * @param list<string> $confirmationKey
	 * @param list<array<string, mixed>> $confirmedRows
	 */
	public function stageBulkUpdate(
		CollectionInterface $collection,
		array $updatedFields,
		array $matched,
		array $unidentifiable,
		array $confirmationKey,
		array $confirmedRows,
		WriteReadback $readback,
	): void {
		$this->invalidateUpdatedIndexes($collection, $updatedFields);

		if ($matched === [] && $unidentifiable === []) {
			return;
		}

		// The pre-write match finds candidates. Triggers can skip or modify their writes.
		[$groups, $unstable] = $this->groupTrackedByKey($collection, $matched, $updatedFields, $confirmationKey);
		$confirmedByKey = [];
		foreach ($confirmationKey === [] ? [] : $confirmedRows as $row) {
			$tuple = extractKeyTuple($confirmationKey, $row);
			if ($tuple !== null) {
				$confirmedByKey[RecordStore::encodeTuple($tuple)] = true;
			}
		}
		$publicationFields = array_fill_keys($updatedFields, true);
		foreach ($groups as $group) {
			$items = $confirmationKey === []
				? $group['items']
				: array_values(array_filter($group['items'], static fn (array $item): bool => isset($confirmedByKey[$item['encoded']])));
			$rows = $this->selectTrackedRows($collection, $group['cols'], $items, fields: $updatedFields, readback: $readback);
			foreach ($group['items'] as $item) {
				$row = $rows[$item['encoded']] ?? null;
				if ($row === null) {
					$this->stageRemoval($item['record'], 'evict');

					continue;
				}
				$this->stageUpdate($item['record'], array_intersect_key($row, $publicationFields));
			}
		}
		foreach ([...$unidentifiable, ...$unstable] as $record) {
			$this->stageRemoval($record, 'evict');
		}
	}

	/**
	 * A preselected record missing from RETURNING may have been changed by a trigger.
	 * Without a preselection the locked rows themselves define the entire match set.
	 *
	 * @param array<int, Record> $candidates
	 * @param list<string> $key
	 * @param list<string> $updatedFields
	 * @param list<array<string, mixed>> $rows
	 */
	public function stageBulkReadback(
		Command $command,
		array $candidates,
		array $key,
		array $updatedFields,
		array $rows,
		bool $preselected,
	): void {
		$removal = $command->logicalOperation === ChangeOperation::Delete;
		if (! $removal) {
			$this->invalidateUpdatedIndexes($command->collection(), $updatedFields);
		}
		if ($candidates === []) {
			return;
		}

		$byKey = [];
		foreach ($candidates as $record) {
			$tuple = extractKeyTuple($key, $this->workingValues[spl_object_id($record)] ?? $record->fields());
			if ($tuple === null) {
				$this->stageRemoval($record, 'evict');

				continue;
			}
			$byKey[RecordStore::encodeTuple($tuple)][] = $record;
		}
		$fields = array_fill_keys($updatedFields, true);
		foreach ($rows as $row) {
			$tuple = extractKeyTuple($key, $row);
			if ($tuple === null) {
				throw new RuntimeException("Incomplete UPDATE readback key on '{$command->collection()->getName()}'.");
			}
			$encoded = RecordStore::encodeTuple($tuple);
			foreach ($byKey[$encoded] ?? [] as $record) {
				if ($removal) {
					$this->stageRemoval($record, 'remove');
				} else {
					$this->stageUpdate($record, array_intersect_key($row, $fields));
				}
			}
			unset($byKey[$encoded]);
		}
		if ($preselected) {
			foreach ($byKey as $records) {
				foreach ($records as $record) {
					$this->stageRemoval($record, 'evict');
				}
			}
		}
	}

	/** @param list<string> $updatedFields */
	private function invalidateUpdatedIndexes(CollectionInterface $collection, array $updatedFields): void
	{
		if ($this->memory === null) {
			return;
		}
		foreach ($this->memory->indexedFieldsOf($collection) as $indexedFields) {
			if (array_intersect($indexedFields, $updatedFields) !== []) {
				$this->invalidatedCollections[spl_object_id($collection)] = true;
				$this->effects[] = ['type' => 'invalidate_collection', 'col' => $collection];

				break;
			}
		}
	}

	/** @param list<Record> $matched
	 * @param list<Record> $unidentifiable
	 */
	public function stageBulkRemoval(array $matched, array $unidentifiable): void
	{
		foreach ($matched as $record) {
			$this->stageRemoval($record, 'remove');
		}
		foreach ($unidentifiable as $record) {
			$this->stageRemoval($record, 'evict');
		}
	}

	/**
	 * @param array<int, Record> $tracked
	 * @param list<array<string, mixed>> $deleted
	 */
	public function stageDelete(Command $command, ConditionList $conditions, array $tracked = [], array $deleted = []): void
	{
		$record = $command->record();
		if ($record !== null) {
			$this->stageRemoval($record, 'remove');

			return;
		}
		if ($this->memory === null) {
			return;
		}

		$collection = $command->collection();
		$slice = $this->extractCorrelationSlice($collection, $conditions);
		if ($slice !== null) {
			[$columns, $values] = $slice;
			$this->invalidatedSlices[spl_object_id($collection)][specKey($columns)][RecordStore::encodeTuple($values)] = true;
			$this->effects[] = ['type' => 'invalidate_slice', 'col' => $collection, 'sliceCols' => $columns, 'sliceVals' => $values];
		} else {
			$this->invalidatedCollections[spl_object_id($collection)] = true;
			$this->effects[] = ['type' => 'invalidate_collection', 'col' => $collection];
		}
		if ($tracked !== []) {
			$key = $collection->getPrimaryKey();
			$removed = [];
			foreach ($deleted as $row) {
				$tuple = extractKeyTuple($key, $row) ?? throw new LogicException('Missing deleted identity.');
				$removed[RecordStore::encodeTuple($tuple)] = true;
			}
			[$groups, $unknown] = $this->groupTrackedByKey($collection, $tracked, requiredKey: $key);
			$matches = [];
			foreach ($groups as $group) {
				foreach ($group['items'] as $item) {
					if (isset($removed[$item['encoded']])) {
						$matches[] = $item['record'];
					}
				}
			}
			$this->stageBulkRemoval($matches, $unknown);

			return;
		}
		$this->reconfirmTracked($collection, $this->collectCandidates($this->memory, $collection, $slice));
	}

	/** @param 'remove'|'evict' $type */
	private function stageRemoval(Record $record, string $type): void
	{
		$oid = spl_object_id($record);
		$colId = spl_object_id($record->collection);
		unset($this->workingValues[$oid], $this->observedFields[$oid], $this->stagedAliveByCollection[$colId][$oid], $this->createdInAttempt[$oid]);
		$this->stagedStatus[$oid] = $type === 'remove' ? 'removed' : 'evicted';
		if ($type === 'evict') {
			$this->evictedByCollection[$colId][$oid] = $record;
		}
		$this->effects[] = ['type' => $type, 'record' => $record];
	}

	/** @return array<int, array<string, true>> Published fields by local record identity. */
	public function publish(): array
	{
		$memory = $this->memory;
		if ($memory === null) {
			return [];
		}

		$publishedFields = [];
		foreach ($this->effects as $item) {
			if ($item['type'] === 'ingest') {
				/** @var Record $rec */
				$rec = $item['record'];
				/** @var array<string, mixed> $vals */
				$vals = $item['values'];
				$memory->ingest($rec->collection, $vals, $rec);
				$oid = spl_object_id($rec);
				foreach (array_keys($vals) as $col) {
					$publishedFields[$oid][$col] = true;
				}

				continue;
			}
			match ($item['type']) {
				'remove' => $memory->remove($item['record']),
				'evict' => $memory->evict($item['record']),
				'invalidate_slice' => $memory->markCoverage($item['col'], $item['sliceCols'], $item['sliceVals'], RelationCoverage::Unknown),
				'invalidate_collection' => $memory->invalidateCollection($item['col']),
			};
		}
		foreach ($this->attempt->pendingCoverageMarks() as $mark) {
			$resolvedVals = [];
			foreach ($mark['values'] as $v) {
				$val = $v instanceof ValueRef ? $this->readReference($v) : $v;
				if (! is_int($val) && ! is_string($val)) {
					throw new RuntimeException('Coverage slice value must resolve to int|string.');
				}
				$resolvedVals[] = $val;
			}
			$memory->markCoverage($mark['collection'], $mark['columns'], $resolvedVals, $mark['coverage']);
		}

		return $publishedFields;
	}

	/**
	 * @param list<string> $updatedColumns
	 * @return list<string>
	 */
	public function stableUpdateKey(CollectionInterface $collection, array $updatedColumns): array
	{
		foreach ($collection->getUniqueKeys() as $key) {
			if (array_intersect($key, $updatedColumns) === []) {
				return $key;
			}
		}

		throw new LogicException("UPDATE readback on '{$collection->getName()}' requires a stable unique key.");
	}

	/**
	 * @param array<string, mixed> $resolved
	 * @return array<string, mixed>|null
	 */
	public function findExistingByUniqueKey(CollectionInterface $col, array $resolved): ?array
	{
		$table = $col->getTable();
		foreach ($col->getUniqueKeyColumns() as $uk) {
			$select = $this->database->table($table)->select('*')->limit(1);
			$complete = true;
			foreach ($uk as $c) {
				if (! array_key_exists($c, $resolved) || $resolved[$c] === null) {
					$complete = false;

					break;
				}
				$select->where(new ComparisonCondition(Expr::column($c), ComparisonOperator::EQ, Expr::literal($resolved[$c])));
			}
			if (! $complete) {
				continue;
			}
			$row = $select->fetchOne();
			if (is_array($row)) {
				return $row;
			}
		}

		return null;
	}

	public function readObservedField(Record $record, string $field, bool &$found): mixed
	{
		$found = false;
		$observed = $this->observedFields[spl_object_id($record)] ?? null;
		if ($observed !== null && array_key_exists($field, $observed)) {
			$found = true;

			return $observed[$field];
		}

		return null;
	}

	public function readReference(ValueRef $reference): mixed
	{
		return $this->attempt->view()->readReference($reference);
	}

	/**
	 * @return array<string, int|string>|null
	 */
	public function resolvedIdentity(Record $record): ?array
	{
		$pk = $record->key()?->getValues();
		if ($pk !== null) {
			return $pk;
		}
		$provisional = $this->attempt->provisionalKey($record);
		if ($provisional !== null) {
			return $provisional->getValues();
		}
		$oid = spl_object_id($record);
		if (! isset($this->workingValues[$oid])) {
			return null;
		}
		$pkCols = collectionPrimaryKey($record->collection);
		if ($pkCols === []) {
			return null;
		}
		$map = [];
		foreach ($pkCols as $pkCol) {
			$val = $this->workingValues[$oid][$pkCol] ?? null;
			if (! is_int($val) && ! is_string($val)) {
				return null;
			}
			$map[$pkCol] = $val;
		}

		return $map;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function identityWhere(Record $record): array
	{
		$oid = spl_object_id($record);
		$source = $this->workingValues[$oid] ?? $record->fields();
		$pkCols = collectionPrimaryKey($record->collection);
		if ($pkCols === []) {
			throw new RuntimeException("Record '{$record->collection->getName()}' has no primary key defined.");
		}
		$where = [];
		foreach ($pkCols as $pkCol) {
			if (! array_key_exists($pkCol, $source) || $source[$pkCol] === null) {
				throw new RuntimeException("Record '{$record->collection->getName()}' lacks primary key '{$pkCol}'.");
			}
			$where[$pkCol] = $source[$pkCol];
		}

		return $where;
	}

	/**
	 * Se ConditionTag::CORRELATION contiver igualdades simples, retorna [columns, resolvedValues]
	 * para restringir a reconfirmação ao bucket exato (indexado sob demanda pelo RecordStore).
	 *
	 * @return array{0: list<string>, 1: list<int|string>}|null
	 */
	private function extractCorrelationSlice(CollectionInterface $col, ConditionList $conditions): ?array
	{
		$items = $conditions->getByTag(ConditionTag::CORRELATION);
		if ($items === []) {
			return null;
		}

		$cols = [];
		$vals = [];
		foreach ($items as $cond) {
			if (
				! $cond instanceof ComparisonCondition
				|| $cond->operator !== ComparisonOperator::EQ
				|| ! $cond->left instanceof ColumnExpr
				|| ! $cond->right instanceof LiteralExpr
			) {
				return null;
			}
			$column = $cond->left->name;
			$field = $col->getFieldNameByColumn($column);
			if ($field === null) {
				return null;
			}
			$val = $this->storage->decode($col, [$column => $cond->right->value])[$field];
			if (! is_int($val) && ! is_string($val)) {
				return null;
			}
			$cols[] = $field;
			$vals[] = $val;
		}

		return [$cols, $vals];
	}

	/**
	 * @param array{list<string>, list<int|string>}|null $slice
	 * @return array<int, Record>
	 */
	private function collectCandidates(RecordStore $memory, CollectionInterface $col, ?array $slice): array
	{
		$memoryRecords = $slice === null
			? $memory->recordsOf($col)
			: $memory->findBy($col, $slice[0], $slice[1]);
		$candidates = [];
		foreach ($memoryRecords as $record) {
			$candidates[spl_object_id($record)] = $record;
		}

		// Track new effects once, keeping the confirmed index intact until commit.
		$effectCount = count($this->effects);
		for (; $this->indexedEffectCount < $effectCount; $this->indexedEffectCount++) {
			$record = $this->effects[$this->indexedEffectCount]['record'] ?? null;
			if ($record !== null) {
				$this->stagedRecords[$record->collection->getName()][spl_object_id($record)] = $record;
			}
		}

		foreach ($this->stagedRecords[$col->getName()] ?? [] as $id => $record) {
			$values = $this->workingValues[$id] ?? null;
			if ($values === null || ($slice !== null && extractKeyTuple($slice[0], $values) !== $slice[1])) {
				unset($candidates[$id]);

				continue;
			}
			$candidates[$id] = $record;
		}

		return $candidates;
	}

	/**
	 * Determina ANTES do UPDATE coletivo (na mesma transação) quais Records já em memória satisfazem
	 * exatamente o WHERE do comando, consultando em chunks apenas as chaves dos candidatos rastreados.
	 *
	 * @param array<int, Record> $candidates
	 * @return array{0: list<Record>, 1: list<Record>} [matchedRecords, unidentifiableRecords]
	 */
	public function matchTrackedForBulkUpdate(
		CollectionInterface $col,
		array $candidates,
		ConditionList $whereConditions,
		WriteReadback $readback,
	): array {
		[$groups, $unidentifiable] = $this->groupTrackedByKey($col, $candidates);
		$matched = [];
		foreach ($groups as $group) {
			$matchedKeys = $this->selectTrackedRows($col, $group['cols'], $group['items'], $whereConditions, readback: $readback);
			foreach ($group['items'] as $item) {
				if (isset($matchedKeys[$item['encoded']])) {
					$matched[] = $item['record'];
				}
			}
			unset($matchedKeys);
		}

		return [$matched, $unidentifiable];
	}

	/**
	 * @param array<int, Record> $candidates
	 */
	private function reconfirmTracked(
		CollectionInterface $col,
		array $candidates,
	): void {
		if ($candidates === []) {
			return;
		}

		[$groups, $unidentifiable] = $this->groupTrackedByKey($col, $candidates);
		foreach ($groups as $group) {
			$survivingKeys = $this->selectTrackedRows($col, $group['cols'], $group['items']);
			foreach ($group['items'] as $item) {
				if (! isset($survivingKeys[$item['encoded']])) {
					$this->stageRemoval($item['record'], 'remove');
				}
			}
			unset($survivingKeys);
		}

		foreach ($unidentifiable as $rec) {
			$this->stageRemoval($rec, 'evict');
		}
	}

	/**
	 * @param array<int, Record> $candidates
	 * @param list<string> $updatedFields
	 * @param list<string> $requiredKey
	 * @return array{array<string, array{cols: list<string>, items: list<array{record: Record, tuple: list<int|string>, encoded: string}>}>, list<Record>}
	 */
	private function groupTrackedByKey(
		CollectionInterface $col,
		array $candidates,
		array $updatedFields = [],
		array $requiredKey = [],
	): array {
		$groups = [];
		$unidentifiable = [];
		$uniqueKeys = $requiredKey === [] ? $col->getUniqueKeys() : [$requiredKey];

		foreach ($candidates as $rec) {
			$fields = $this->workingValues[spl_object_id($rec)] ?? $rec->fields();
			foreach ($uniqueKeys as $keyCols) {
				if (array_intersect($keyCols, $updatedFields) !== []) {
					continue;
				}
				$tuple = extractKeyTuple($keyCols, $fields);
				if ($tuple !== null) {
					$spec = specKey($keyCols);
					$groups[$spec] ??= ['cols' => $keyCols, 'items' => []];
					$groups[$spec]['items'][] = [
						'record' => $rec,
						'tuple' => $tuple,
						'encoded' => RecordStore::encodeTuple($tuple),
					];

					continue 2;
				}
			}

			$unidentifiable[] = $rec;
		}

		return [$groups, $unidentifiable];
	}

	/**
	 * @param list<string> $keyCols
	 * @param list<array{record: Record, tuple: list<int|string>, encoded: string}> $items
	 * @param list<string> $fields
	 * @return array<string, array<string, mixed>>
	 */
	private function selectTrackedRows(
		CollectionInterface $collection,
		array $keyCols,
		array $items,
		?ConditionList $whereConditions = null,
		array $fields = [],
		WriteReadback $readback = WriteReadback::Standard,
	): array {
		$colCount = count($keyCols);
		$chunkSize = $colCount === 1 ? 200 : max(1, min(100, intdiv(400, $colCount)));
		$selectedRows = [];

		foreach (array_chunk($items, $chunkSize) as $chunk) {
			$select = $this->database->table($collection->getTable())->select(...$this->storage->columns($collection, [...$keyCols, ...$fields]));
			$storedKeys = array_map(fn (array $item): array => [
				'tuple' => array_values($this->storage->encode($collection, array_combine($keyCols, $item['tuple']))),
			], $chunk);
			$select->where(self::buildKeyChunkCondition($this->storage->columns($collection, $keyCols), $storedKeys));
			foreach ($whereConditions?->getItems() ?? [] as $item) {
				$select->conditions()->addItem($item);
			}

			$rows = $readback->fetch($select);
			foreach ($rows as $row) {
				$decoded = $this->storage->decode($collection, $row);
				$tuple = extractKeyTuple($keyCols, $decoded);
				if ($tuple !== null) {
					$selectedRows[RecordStore::encodeTuple($tuple)] = $decoded;
				}
			}
		}

		return $selectedRows;
	}

	/**
	 * @param list<string> $keyCols
	 * @param list<array{tuple: list<mixed>}> $chunk
	 */
	private static function buildKeyChunkCondition(array $keyCols, array $chunk): ConditionInterface
	{
		if (count($keyCols) === 1) {
			return new InCondition(
				Expr::column($keyCols[0]),
				array_map(static fn (array $item) => Expr::literal($item['tuple'][0]), $chunk),
			);
		}

		$orBranches = [];
		foreach ($chunk as $item) {
			$andParts = [];
			foreach ($keyCols as $i => $c) {
				$andParts[] = new ComparisonCondition(
					Expr::column($c),
					ComparisonOperator::EQ,
					Expr::literal($item['tuple'][$i]),
				);
			}
			$orBranches[] = Expr::and(...$andParts);
		}

		return count($orBranches) === 1 ? $orBranches[0] : Expr::or(...$orBranches);
	}
}
