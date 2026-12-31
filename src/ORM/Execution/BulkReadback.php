<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use function array_chunk;
use function array_diff;
use function array_fill_keys;
use function array_intersect;
use function array_intersect_key;
use function array_map;
use function count;
use function intdiv;
use LogicException;
use function max;
use function min;
use ON\Data\Database\StorageValues;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ComparisonOperator;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Write\WriteReadback;
use RuntimeException;

/** @internal Restrict bulk readback to the rows tracked in the transaction store. */
final readonly class BulkReadback
{
	public function __construct(
		private Database $database,
		private Attempt $attempt,
		private StorageValues $storage,
		private RecordStore $recordStore,
	) {
	}

	/** @return list<Record> */
	public function getCandidates(CollectionInterface $collection, ConditionList $conditions): array
	{
		return $this->recordStore->query($this->extractCorrelationSlice($collection, $conditions) ?? $collection)->getAll();
	}

	/**
	 * @param list<string> $updatedFields
	 * @param list<Record> $matched
	 * @param list<Record> $unidentifiable
	 */
	public function refresh(
		CollectionInterface $collection,
		array $updatedFields,
		array $matched,
		array $unidentifiable,
		WriteReadback $readback,
	): void {
		$this->invalidateUpdatedIndexes($collection, $updatedFields);

		// Triggers can skip or change a write. Re-read by a key the update leaves intact.
		[$groups, $unstable] = $this->groupTrackedByKey($collection, $matched, $updatedFields);
		$fields = array_fill_keys($updatedFields, true);
		foreach ($groups as $group) {
			$rows = $this->selectTrackedRows($collection, $group['fields'], $group['items'], fields: $updatedFields, readback: $readback);
			foreach ($group['items'] as $item) {
				$row = $rows[$item['encoded']] ?? null;
				if ($row === null) {
					$this->recordStore->remove($item['record']);

					continue;
				}
				$this->attempt->ingest($item['record'], array_intersect_key($row, $fields));
			}
		}
		foreach ([...$unidentifiable, ...$unstable] as $record) {
			$this->recordStore->remove($record);
		}
	}

	/**
	 * A preselected record missing from RETURNING may have been changed by a trigger.
	 * Without a preselection the locked rows themselves define the entire match set.
	 *
	 * @param list<Record> $candidates
	 * @param list<string> $key
	 * @param list<string> $updatedFields
	 * @param list<array<string, mixed>> $rows
	 */
	public function applyRows(
		Command $command,
		array $candidates,
		array $key,
		array $updatedFields,
		array $rows,
		bool $preselected,
	): void {
		$removal = $command->kind === ChangeOperation::Delete || $command->logicalOperation === ChangeOperation::Delete;
		if (! $removal) {
			$this->invalidateUpdatedIndexes($command->getCollection(), $updatedFields);
		}
		if ($candidates === []) {
			return;
		}

		$byKey = [];
		foreach ($candidates as $record) {
			$tuple = $record->getScalarTuple($key);
			if ($tuple === null) {
				$this->recordStore->remove($record);

				continue;
			}
			$byKey[KeyTuple::encode($tuple)][] = $record;
		}
		$fields = array_fill_keys($updatedFields, true);
		foreach ($rows as $row) {
			$tuple = KeyTuple::extract($key, $row);
			if ($tuple === null) {
				throw new RuntimeException("Incomplete bulk readback key on '{$command->getCollection()->getName()}'.");
			}
			$encoded = KeyTuple::encode($tuple);
			foreach ($byKey[$encoded] ?? [] as $record) {
				if ($removal) {
					$this->recordStore->remove($record, rememberDeletion: true);
				} else {
					$this->attempt->ingest($record, array_intersect_key($row, $fields));
				}
			}
			unset($byKey[$encoded]);
		}
		if ($preselected) {
			foreach ($byKey as $records) {
				foreach ($records as $record) {
					$this->recordStore->remove($record);
				}
			}
		}
	}

	/** @param list<string> $updatedFields */
	private function invalidateUpdatedIndexes(CollectionInterface $collection, array $updatedFields): void
	{
		foreach ($this->recordStore->getIndexedFields($collection) as $indexedFields) {
			if (array_intersect($indexedFields, $updatedFields) !== []) {
				$this->recordStore->invalidateCollection($collection);

				break;
			}
		}
	}

	/**
	 * The old referenced tuple may be absent from a partial owner or compare
	 * differently under SQL collation. Check tracked dependents by their own keys.
	 *
	 * @param list<string> $updatedFields
	 */
	public function refreshCascades(CollectionInterface $collection, array $updatedFields): void
	{
		$registry = $collection->getRegistry();
		$affected = $this->getCascadingFields($collection, $updatedFields);
		if ($affected === []) {
			return;
		}
		foreach ($this->recordStore->getCollections() as $dependent) {
			$fields = $affected[$dependent->getName()] ?? [];
			if ($fields === [] || $dependent->getRegistry() !== $registry) {
				continue;
			}
			$this->invalidateUpdatedIndexes($dependent, $fields);
			$tracked = [];
			foreach ($this->recordStore->query($dependent) as $record) {
				if (! $this->recordStore->isConfirmed($record)) {
					continue;
				}
				foreach ($fields as $field) {
					if (isset($record->getFields()[$field])) {
						$tracked[] = $record;

						break;
					}
				}
			}
			$this->reconfirmTracked($dependent, $tracked, ChangeOperation::Update, $fields);
		}
	}

	/**
	 * @param list<string> $updatedFields
	 * @return array<string, list<string>>
	 */
	private function getCascadingFields(CollectionInterface $collection, array $updatedFields): array
	{
		$registry = $collection->getRegistry();
		$pending = [[$collection->getName(), $updatedFields]];
		$affected = [];
		while ($pending !== []) {
			[$source, $fields] = array_pop($pending);
			foreach ($registry->getReferencingForeignKeys($source) as $spec) {
				$changed = array_intersect($spec->referencedFields, $fields);
				if ($changed === []) {
					continue;
				}

				$target = $spec->owningCollection;
				$changes = match ($spec->onUpdate) {
					ForeignKeyAction::CASCADE => array_intersect_key($spec->owningFields, $changed),
					ForeignKeyAction::SET_NULL, ForeignKeyAction::SET_DEFAULT => $spec->owningFields,
					default => [],
				};
				$new = array_diff($changes, $affected[$target] ?? []);
				if ($new !== []) {
					$affected[$target] = [...($affected[$target] ?? []), ...$new];
					$pending[] = [$target, $new];
				}
			}
		}

		return $affected;
	}

	/** @param list<Record> $matched
	 * @param list<Record> $unidentifiable
	 */
	public function remove(array $matched, array $unidentifiable): void
	{
		foreach ($matched as $record) {
			$this->recordStore->remove($record, rememberDeletion: true);
		}
		foreach ($unidentifiable as $record) {
			$this->recordStore->remove($record);
		}
	}

	/** @param list<array<string, mixed>> $deleted */
	public function delete(Command $command, ConditionList $conditions, array $deleted): void
	{
		$collection = $command->getCollection();
		$slice = $this->extractCorrelationSlice($collection, $conditions);
		if ($slice !== null) {
			$this->recordStore->markCoverage($slice, RelationCoverage::Unknown);
		} else {
			$this->recordStore->invalidateCollection($collection);
		}
		$tracked = $this->recordStore->query($slice ?? $collection)->getAll();
		if ($collection->hasPrimaryKey() && isset($deleted[0]) && KeyTuple::extract($collection->getPrimaryKey(), $deleted[0]) !== null) {
			$this->applyRows($command, $tracked, $collection->getPrimaryKey(), [], $deleted, preselected: false);

			return;
		}
		$this->reconfirmTracked($collection, $tracked, ChangeOperation::Delete);
	}

	/**
	 * @param list<string> $updatedFields
	 * @return list<string>
	 */
	public function getStableUpdateKey(CollectionInterface $collection, array $updatedFields): array
	{
		foreach ($collection->getUniqueKeys() as $key) {
			if (array_intersect($key, $updatedFields) === []) {
				return $key;
			}
		}

		throw new LogicException("UPDATE readback on '{$collection->getName()}' requires a stable unique key.");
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
			$val = $this->storage->decodeValue($col->getFields()->get($field), $cond->right->value);
			if (! is_scalar($val)) {
				return null;
			}
			$cols[] = $field;
			$vals[] = $val;
		}

		return new RecordSlice($col, $cols, $vals);
	}

	/**
	 * Match tracked keys before the UPDATE can change fields used by its predicate.
	 *
	 * @param list<Record> $candidates
	 * @return array{0: list<Record>, 1: list<Record>} [matchedRecords, unidentifiableRecords]
	 */
	public function matchTracked(
		CollectionInterface $col,
		array $candidates,
		ConditionList $whereConditions,
		WriteReadback $readback,
	): array {
		[$groups, $unidentifiable] = $this->groupTrackedByKey($col, $candidates);
		$matched = [];
		foreach ($groups as $group) {
			$matchedKeys = $this->selectTrackedRows($col, $group['fields'], $group['items'], $whereConditions, readback: $readback);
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
	 * @param list<Record> $candidates
	 * @param list<string> $fields
	 */
	private function reconfirmTracked(
		CollectionInterface $col,
		array $candidates,
		ChangeOperation $operation,
		array $fields = [],
	): void {
		if ($candidates === []) {
			return;
		}

		// A cascade can move the primary key itself. Verify the old identities
		// and retire missing ones without guessing the new keys.
		[$groups, $unidentifiable] = $this->groupTrackedByKey($col, $candidates);
		foreach ($groups as $group) {
			$extra = array_values(array_diff($fields, $group['fields']));
			// Our cascades are visible to a plain read. Locking every candidate
			// would also lock unrelated owners' rows until commit.
			$rows = $this->selectTrackedRows($col, $group['fields'], $group['items'], fields: $extra);
			foreach ($group['items'] as $item) {
				$record = $item['record'];
				$row = $rows[$item['encoded']] ?? null;
				if ($row === null) {
					$this->recordStore->remove($record, rememberDeletion: $operation === ChangeOperation::Delete);

					continue;
				}
				$changes = [];
				foreach ($extra as $field) {
					if ($record->has($field) && $record->get($field) !== $row[$field]) {
						$changes[$field] = $row[$field];
					}
				}
				if ($changes !== []) {
					$this->attempt->ingest($record, $changes);
				}
			}
		}

		foreach ($unidentifiable as $rec) {
			$this->recordStore->remove($rec);
		}
	}

	/**
	 * @param list<Record> $candidates
	 * @param list<string> $updatedFields
	 * @return array{array<string, array{fields: list<string>, items: list<array{record: Record, tuple: list<scalar>, encoded: string}>}>, list<Record>}
	 */
	private function groupTrackedByKey(
		CollectionInterface $col,
		array $candidates,
		array $updatedFields = [],
	): array {
		$groups = [];
		$unidentifiable = [];
		$uniqueKeys = $col->getUniqueKeys();

		foreach ($candidates as $rec) {
			foreach ($uniqueKeys as $keyFields) {
				if (array_intersect($keyFields, $updatedFields) !== []) {
					continue;
				}
				$tuple = $rec->getScalarTuple($keyFields);
				if ($tuple !== null) {
					$spec = KeyTuple::encodeSpec($keyFields);
					$groups[$spec] ??= ['fields' => $keyFields, 'items' => []];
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
	 * @param list<string> $keyFields
	 * @param list<array{record: Record, tuple: list<scalar>, encoded: string}> $items
	 * @param list<string> $fields
	 * @return array<string, array<string, mixed>>
	 */
	private function selectTrackedRows(
		CollectionInterface $collection,
		array $keyFields,
		array $items,
		?ConditionList $whereConditions = null,
		array $fields = [],
		WriteReadback $readback = WriteReadback::Standard,
	): array {
		$colCount = count($keyFields);
		$chunkSize = $colCount === 1 ? 200 : max(1, min(100, intdiv(400, $colCount)));
		$selectedRows = [];

		$keyColumns = $collection->getFields()->getColumnNames($keyFields);
		$columns = $collection->getFields()->getColumnNames([...$keyFields, ...$fields]);
		foreach (array_chunk($items, $chunkSize) as $chunk) {
			$select = $this->database->table($collection->getTable())->select(...$columns);
			$keys = array_map(fn (array $item): array => $this->storage->encode($collection, array_combine($keyFields, $item['tuple'])), $chunk);
			$select->where(self::keyCondition($keyColumns, $keys));
			foreach ($whereConditions?->getItems() ?? [] as $item) {
				$select->conditions()->addItem($item);
			}

			$rows = $readback->fetch($select);
			foreach ($rows as $row) {
				$decoded = $this->storage->decode($collection, $row);
				$tuple = KeyTuple::extract($keyFields, $decoded);
				if ($tuple !== null) {
					$selectedRows[KeyTuple::encode($tuple)] = $decoded;
				}
			}
		}

		return $selectedRows;
	}

	/**
	 * @param list<string> $columns
	 * @param list<array<string, mixed>> $keys
	 */
	private static function keyCondition(array $columns, array $keys): ConditionInterface
	{
		if (count($columns) === 1) {
			return Expr::column($columns[0])->in(array_column($keys, $columns[0]));
		}

		$matches = [];
		foreach ($keys as $key) {
			$parts = [];
			foreach ($key as $column => $value) {
				$parts[] = Expr::column($column)->eq($value);
			}
			$matches[] = Expr::and(...$parts);
		}

		return count($matches) === 1 ? $matches[0] : Expr::or(...$matches);
	}
}
