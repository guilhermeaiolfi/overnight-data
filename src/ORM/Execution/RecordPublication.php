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

/** @internal Matches bulk write effects to records and publishes staged Attempt effects on commit. */
final class RecordPublication
{
	private readonly ?RecordStore $memory;

	public function __construct(
		private readonly Database $database,
		private readonly Attempt $attempt,
		private readonly StorageValues $storage,
	) {
		$this->memory = $attempt->records();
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
			foreach ($this->attempt->stagedEffects() as $effect) {
				if ($effect['type'] === 'ingest' && $effect['record']->collection === $collection
					&& extractKeyTuple($key, $effect['values'] + $effect['record']->fields()) === $tuple) {
					throw new LogicException("Identity on '{$collection->getName()}' belongs to an unpublished flush write.");
				}
			}
		}
	}

	/** @return list<Record> */
	public function bulkCandidates(CollectionInterface $collection, ConditionList $conditions): array
	{
		return $this->attempt->effectiveRecords($collection, $this->extractCorrelationSlice($collection, $conditions));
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
					$this->attempt->stageRemoval($item['record'], 'evict');

					continue;
				}
				$this->attempt->stageUpdate($item['record'], array_intersect_key($row, $publicationFields));
			}
		}
		foreach ([...$unidentifiable, ...$unstable] as $record) {
			$this->attempt->stageRemoval($record, 'evict');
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
			$tuple = extractKeyTuple($key, $this->attempt->fields($record));
			if ($tuple === null) {
				$this->attempt->stageRemoval($record, 'evict');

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
					$this->attempt->stageRemoval($record, 'remove');
				} else {
					$this->attempt->stageUpdate($record, array_intersect_key($row, $fields));
				}
			}
			unset($byKey[$encoded]);
		}
		if ($preselected) {
			foreach ($byKey as $records) {
				foreach ($records as $record) {
					$this->attempt->stageRemoval($record, 'evict');
				}
			}
		}
	}

	/** @param list<string> $updatedFields */
	private function invalidateUpdatedIndexes(CollectionInterface $collection, array $updatedFields): void
	{
		if ($this->memory === null) {
			if ($updatedFields !== []) {
				$this->attempt->invalidateCollection($collection);
			}

			return;
		}
		foreach ($this->memory->indexedFieldsOf($collection) as $indexedFields) {
			if (array_intersect($indexedFields, $updatedFields) !== []) {
				$this->attempt->invalidateCollection($collection);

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
			$this->attempt->stageRemoval($record, 'remove');
		}
		foreach ($unidentifiable as $record) {
			$this->attempt->stageRemoval($record, 'evict');
		}
	}

	/**
	 * @param array<int, Record> $tracked
	 * @param list<array<string, mixed>> $deleted
	 */
	public function stageBulkDelete(Command $command, ConditionList $conditions, array $tracked = [], array $deleted = []): void
	{
		$collection = $command->collection();
		$slice = $this->extractCorrelationSlice($collection, $conditions);
		if ($slice !== null) {
			[$columns, $values] = $slice;
			$this->attempt->invalidateSlice($collection, $columns, $values);
		} else {
			$this->attempt->invalidateCollection($collection);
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
		$this->reconfirmTracked($collection, $this->attempt->effectiveRecords($collection, $slice));
	}

	/** @return array<int, array<string, true>> Published fields by local record identity. */
	public function publish(): array
	{
		$memory = $this->memory;
		if ($memory === null) {
			return [];
		}

		$publishedFields = [];
		foreach ($this->attempt->stagedEffects() as $item) {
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
			if ($item['type'] === 'evict') {
				$rec = $item['record'];
				$memory->evict($rec);
				foreach ($memory->indexedFieldsOf($rec->collection) as $indexedFields) {
					$tuple = extractKeyTuple($indexedFields, $item['confirmed']);
					if ($tuple !== null && $memory->coverage($rec->collection, $indexedFields, $tuple) === RelationCoverage::Full) {
						$memory->markCoverage($rec->collection, $indexedFields, $tuple, RelationCoverage::Unknown);
					}
				}

				continue;
			}
			match ($item['type']) {
				'remove' => $memory->remove($item['record']),
				'invalidate_slice' => $memory->markCoverage($item['col'], $item['sliceCols'], $item['sliceVals'], RelationCoverage::Unknown),
				'invalidate_collection' => $memory->invalidateCollection($item['col']),
			};
		}
		foreach ($this->attempt->pendingCoverageMarks() as $mark) {
			$resolvedVals = [];
			foreach ($mark['values'] as $v) {
				if ($v instanceof ValueRef) {
					$fields = $this->attempt->fields($v->record);
					$field = $v->fieldName();
					if (! array_key_exists($field, $fields)) {
						continue 2;
					}
					$val = $fields[$field];
				} else {
					$val = $v;
				}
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

	/**
	 * @return array<string, mixed>
	 */
	public function identityWhere(Record $record): array
	{
		$source = $this->attempt->fields($record);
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
					$this->attempt->stageRemoval($item['record'], 'remove');
				}
			}
			unset($survivingKeys);
		}

		foreach ($unidentifiable as $rec) {
			$this->attempt->stageRemoval($rec, 'evict');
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
			$fields = $this->attempt->fields($rec);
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
