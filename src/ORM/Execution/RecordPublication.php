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
use LogicException;
use function max;
use function min;
use ON\Data\Database\WriteReadback;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Record\ValueRef;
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

/** @internal Matches write effects to records and holds them until the attempt commits. */
final class RecordPublication
{
	/** @var array<array-key, array<string, mixed>|null> */
	private array $workingValues = [];

	/**
	 * @var list<
	 *     array{type: 'ingest', record: Record, values: array<string, mixed>}
	 *     |array{type: 'remove'|'evict', record: Record}
	 *     |array{type: 'invalidate_collection', col: CollectionInterface}
	 *     |array{type: 'invalidate_slice', slice: RecordSlice}
	 * >
	 */
	private array $effects = [];

	/** @var array<string, array<array-key, Record>> */
	private array $stagedRecords = [];
	private int $indexedEffectCount = 0;

	private readonly ?RecordStore $recordStore;

	public function __construct(
		private readonly Database $database,
		private readonly Attempt $attempt,
		private readonly StorageValues $storage,
	) {
		$this->recordStore = $attempt->recordStore;
	}

	/** @return array<array-key, array<string, mixed>|null> */
	public function getWorkingValues(): array
	{
		return $this->workingValues;
	}

	/** @param array<string, mixed> $values Existing row recovered after a conflict. */
	public function stageExisting(Record $provisional, array $values): void
	{
		$collection = $provisional->collection;
		$key = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$tuple = $key === [] ? null : KeyTuple::extract($key, $values);
		$known = $tuple === null ? null : $this->recordStore?->find($collection->getKey($tuple));
		if ($known !== null && $this->stillOccupies($known, $key, $tuple)) {
			// Commands may still reference the provisional record until publication.
			$this->workingValues[$provisional->getIdentityHash()] = $values;
			$this->stageInsert($known, $values);

			return;
		}

		$this->stageInsert($provisional, $values);
	}

	/** @param array<string, mixed> $values */
	public function stageInsert(Record $record, array $values): void
	{
		$collection = $record->collection;
		if ($this->recordStore !== null) {
			foreach ($collection->getUniqueKeys() as $key) {
				$tuple = KeyTuple::extract($key, $values);
				if ($tuple === null) {
					continue;
				}
				$existing = $this->recordStore->query(new RecordSlice($collection, $key, $tuple))->getOne();
				if ($existing !== null && ! $record->sameRow($existing) && $this->stillOccupies($existing, $key, $tuple)) {
					throw new RuntimeException(
						"Identity collision on '{$collection->getName()}': inserted key already exists in RecordStore for another Record.",
					);
				}
			}
		}

		$this->workingValues[$record->getIdentityHash()] = $values;
		$this->effects[] = ['type' => 'ingest', 'record' => $record, 'values' => $values];
	}

	/** @param list<string> $key @param list<scalar> $tuple */
	private function stillOccupies(Record $record, array $key, array $tuple): bool
	{
		$working = $this->workingValues[$record->getIdentityHash()] ?? null;
		if ($working !== null) {
			$current = KeyTuple::extract($key, $working);

			return $current !== null && KeyTuple::encode($current) === KeyTuple::encode($tuple);
		}

		for ($i = count($this->effects) - 1; $i >= 0; $i--) {
			$effect = $this->effects[$i];
			if ($record->sameRow($effect['record'] ?? null)) {
				return $effect['type'] !== 'remove';
			}
		}

		return true;
	}

	/** @param array<string, mixed> $values */
	public function stageUpdate(Record $record, array $values): void
	{
		$id = $record->getIdentityHash();
		$this->workingValues[$id] = array_replace($this->workingValues[$id] ?? ($this->recordStore?->getCurrent($record) ?? $record)->getFields(), $values);
		$this->effects[] = ['type' => 'ingest', 'record' => $record, 'values' => $values];
	}

	/** @return array<array-key, Record> */
	public function getBulkCandidates(CollectionInterface $collection, ConditionList $conditions): array
	{
		if ($this->recordStore === null) {
			return [];
		}

		return $this->collectCandidates($this->recordStore, $collection, $this->extractCorrelationSlice($collection, $conditions));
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
			$tuple = KeyTuple::extract($confirmationKey, $row);
			if ($tuple !== null) {
				$confirmedByKey[KeyTuple::encode($tuple)] = true;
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
	 * @param array<array-key, Record> $candidates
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
			$this->invalidateUpdatedIndexes($command->getCollection(), $updatedFields);
		}
		if ($candidates === []) {
			return;
		}

		$byKey = [];
		foreach ($candidates as $record) {
			$tuple = KeyTuple::extract($key, $this->workingValues[$record->getIdentityHash()] ?? $record->getFields());
			if ($tuple === null) {
				$this->stageRemoval($record, 'evict');

				continue;
			}
			$byKey[KeyTuple::encode($tuple)][] = $record;
		}
		$fields = array_fill_keys($updatedFields, true);
		foreach ($rows as $row) {
			$tuple = KeyTuple::extract($key, $row);
			if ($tuple === null) {
				throw new RuntimeException("Incomplete UPDATE readback key on '{$command->getCollection()->getName()}'.");
			}
			$encoded = KeyTuple::encode($tuple);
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
		if ($this->recordStore === null) {
			return;
		}
		foreach ($this->recordStore->getIndexedFields($collection) as $indexedFields) {
			if (array_intersect($indexedFields, $updatedFields) !== []) {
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
	 * @param array<array-key, Record> $tracked
	 * @param list<array<string, mixed>> $deleted
	 */
	public function stageDelete(Command $command, ConditionList $conditions, array $tracked = [], array $deleted = []): void
	{
		$record = $command->getRecord();
		if ($record !== null) {
			$this->stageRemoval($record, 'remove');

			return;
		}
		if ($this->recordStore === null) {
			return;
		}

		$collection = $command->getCollection();
		$slice = $this->extractCorrelationSlice($collection, $conditions);
		if ($slice !== null) {
			$this->effects[] = ['type' => 'invalidate_slice', 'slice' => $slice];
		} else {
			$this->effects[] = ['type' => 'invalidate_collection', 'col' => $collection];
		}
		if ($tracked !== []) {
			$key = $collection->getPrimaryKey();
			$removed = [];
			foreach ($deleted as $row) {
				$tuple = KeyTuple::extract($key, $row) ?? throw new LogicException('Missing deleted identity.');
				$removed[KeyTuple::encode($tuple)] = true;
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
		$this->reconfirmTracked($collection, $this->collectCandidates($this->recordStore, $collection, $slice));
	}

	/** @param 'remove'|'evict' $type */
	private function stageRemoval(Record $record, string $type): void
	{
		// Keep removal distinct from a row untouched by this attempt.
		$this->workingValues[$record->getIdentityHash()] = null;
		$this->effects[] = ['type' => $type, 'record' => $record];
	}

	/** @return array<array-key, array<string, true>> Published fields by local record identity. */
	public function publish(): array
	{
		$recordStore = $this->recordStore;
		if ($recordStore === null) {
			return [];
		}

		$publishedFields = [];
		foreach ($this->effects as $item) {
			if ($item['type'] === 'ingest') {
				/** @var Record $rec */
				$rec = $item['record'];
				$target = $this->attempt->getResult($rec);
				/** @var array<string, mixed> $vals */
				$vals = $item['values'];
				$rec = $recordStore->ingest($rec->collection, $vals, $target);
				$rowId = $rec->getIdentityHash();
				foreach (array_keys($vals) as $col) {
					$publishedFields[$rowId][$col] = true;
				}

				continue;
			}
			match ($item['type']) {
				'remove' => $recordStore->remove($this->attempt->getResult($item['record'])),
				'evict' => $recordStore->evict($this->attempt->getResult($item['record'])),
				'invalidate_slice' => $recordStore->markCoverage($item['slice'], RelationCoverage::Unknown),
				'invalidate_collection' => $recordStore->invalidateCollection($item['col']),
			};
		}
		foreach ($this->attempt->pendingCoverageMarks() as $mark) {
			$resolvedVals = [];
			foreach ($mark['values'] as $v) {
				$val = $v instanceof ValueRef ? $this->readReference($v) : $v;
				if (! is_scalar($val)) {
					throw new RuntimeException('Coverage slice value must resolve to a scalar.');
				}
				$resolvedVals[] = $val;
			}
			$recordStore->markCoverage(new RecordSlice($mark['collection'], $mark['columns'], $resolvedVals), $mark['coverage']);
		}

		return $publishedFields;
	}

	/**
	 * @param list<string> $updatedColumns
	 * @return list<string>
	 */
	public function getStableUpdateKey(CollectionInterface $collection, array $updatedColumns): array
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
	 * @param list<string> $required Additional columns that must agree with the unique match.
	 * @return array<string, mixed>|null
	 */
	public function findExistingByUniqueKey(CollectionInterface $col, array $resolved, array $required = []): ?array
	{
		$table = $col->getTable();
		foreach ($col->getUniqueKeyColumns() as $uk) {
			$select = $this->database->table($table)->select('*')->limit(1);
			$complete = true;
			foreach (array_unique([...$uk, ...$required]) as $c) {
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

	public function resolve(ValueRef $reference): int|float|string|bool|null|ValueRef
	{
		$id = $reference->record->getIdentityHash();
		if (array_key_exists($id, $this->workingValues) && $this->workingValues[$id] === null) {
			return $reference;
		}

		return $reference->resolve($this->workingValues[$id] ?? [], $this->recordStore);
	}

	public function readReference(ValueRef $reference): int|float|string|bool|null
	{
		$resolved = $this->resolve($reference);
		if (! $resolved instanceof ValueRef) {
			return $resolved;
		}

		$field = $reference->getFieldName();

		throw new RuntimeException("Unresolved ValueRef '{$reference->record->collection->getName()}.{$field}'.");
	}

	/**
	 * @return array<string, scalar>|null
	 */
	public function getResolvedIdentity(Record $record): ?array
	{
		$pk = $record->getKey()?->getValues();
		if ($pk !== null) {
			return $pk;
		}
		$provisional = $this->attempt->provisionalKey($record);
		if ($provisional !== null) {
			return $provisional->getValues();
		}
		$rowId = $record->getIdentityHash();
		if (! isset($this->workingValues[$rowId])) {
			return null;
		}
		$pkCols = $record->collection->hasPrimaryKey() ? $record->collection->getPrimaryKey() : [];
		if ($pkCols === []) {
			return null;
		}
		$map = [];
		foreach ($pkCols as $pkCol) {
			$val = $this->workingValues[$rowId][$pkCol] ?? null;
			if (! is_scalar($val)) {
				return null;
			}
			$map[$pkCol] = $val;
		}

		return $map;
	}

	public function resolveKey(Record $record): Key
	{
		$rowId = $record->getIdentityHash();
		$source = $this->workingValues[$rowId] ?? $record->getFields();
		$pkCols = $record->collection->hasPrimaryKey() ? $record->collection->getPrimaryKey() : [];
		if ($pkCols === []) {
			throw new RuntimeException("Record '{$record->collection->getName()}' has no primary key defined.");
		}
		$values = [];
		foreach ($pkCols as $pkCol) {
			if (! array_key_exists($pkCol, $source) || $source[$pkCol] === null) {
				throw new RuntimeException("Record '{$record->collection->getName()}' lacks primary key '{$pkCol}'.");
			}
			$values[$pkCol] = $source[$pkCol];
		}

		return new Key($record->collection, $values);
	}

	/**
	 * When ConditionTag::CORRELATION holds simple equalities, return the exact RecordSlice
	 * to narrow reconfirmation to that bucket (indexed on demand by RecordStore).
	 */
	private function extractCorrelationSlice(CollectionInterface $col, ConditionList $conditions): ?RecordSlice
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
			if (! is_scalar($val)) {
				return null;
			}
			$cols[] = $field;
			$vals[] = $val;
		}

		return new RecordSlice($col, $cols, $vals);
	}

	/**
	 * @return array<array-key, Record>
	 */
	private function collectCandidates(RecordStore $recordStore, CollectionInterface $col, ?RecordSlice $slice): array
	{
		$storedRecords = $recordStore->query($slice ?? $col);
		$candidates = [];
		foreach ($storedRecords as $record) {
			$candidates[$record->getIdentityHash()] = $record;
		}

		// Track new effects once, keeping the confirmed index intact until commit.
		$effectCount = count($this->effects);
		for (; $this->indexedEffectCount < $effectCount; $this->indexedEffectCount++) {
			$record = $this->effects[$this->indexedEffectCount]['record'] ?? null;
			if ($record !== null) {
				$this->stagedRecords[$record->collection->getName()][$record->getIdentityHash()] = $record;
			}
		}

		foreach ($this->stagedRecords[$col->getName()] ?? [] as $id => $record) {
			$values = $this->workingValues[$id] ?? null;
			if ($values === null || ($slice !== null && ! $slice->matches($values))) {
				unset($candidates[$id]);

				continue;
			}
			$candidates[$id] = $record;
		}

		return $candidates;
	}

	/**
	 * Determine BEFORE a collective UPDATE (in the same transaction) which tracked Records
	 * satisfy the command's WHERE clause by querying only tracked keys in chunks.
	 *
	 * @param array<array-key, Record> $candidates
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
	 * @param array<array-key, Record> $candidates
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
	 * @param array<array-key, Record> $candidates
	 * @param list<string> $updatedFields
	 * @param list<string> $requiredKey
	 * @return array{array<string, array{cols: list<string>, items: list<array{record: Record, tuple: list<scalar>, encoded: string}>}>, list<Record>}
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
			$fields = $this->workingValues[$rec->getIdentityHash()] ?? $rec->getFields();
			foreach ($uniqueKeys as $keyCols) {
				if (array_intersect($keyCols, $updatedFields) !== []) {
					continue;
				}
				$tuple = KeyTuple::extract($keyCols, $fields);
				if ($tuple !== null) {
					$spec = KeyTuple::encodeSpec($keyCols);
					$groups[$spec] ??= ['cols' => $keyCols, 'items' => []];
					$groups[$spec]['items'][] = [
						'record' => $rec,
						'tuple' => $tuple,
						'encoded' => KeyTuple::encode($tuple),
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
	 * @param list<array{record: Record, tuple: list<scalar>, encoded: string}> $items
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
				$tuple = KeyTuple::extract($keyCols, $decoded);
				if ($tuple !== null) {
					$selectedRows[KeyTuple::encode($tuple)] = $decoded;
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
