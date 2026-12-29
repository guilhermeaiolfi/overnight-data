<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_reverse;
use Closure;
use function is_array;
use function spl_object_id;
use function strlen;
use WeakMap;

/** @internal First changes in one atomic scope, in mutation order. */
final class RecordStoreJournal
{
	/** @var array<int, WeakMap<object, RecordContextInterface|false>> One undo map per record, even with many DTOs. */
	private array $contexts = [];

	/** @var array<int, Record> */
	private array $contextRecords = [];

	/** @var list<Record> Retain appended records for this scope so object IDs cannot be reused before rollback. */
	private array $appendedRecords = [];

	/** @var array<int, Record> First touched records in this scope, keyed by spl_object_id. */
	private array $records = [];

	/** @var array<int, SharedState> Original SharedState for each touched record. */
	private array $recordStates = [];

	/** @var array<string, array{0: int, 1: int}|Closure(): void> */
	private array $undo = [];

	/** @var array<string, array{state: object, absorb: Closure, rollback: Closure}> */
	private array $participants = [];

	public function rememberContext(Record $record, object $owner): void
	{
		$id = spl_object_id($record);
		$this->contextRecords[$id] = $record;
		$this->contexts[$id] ??= new WeakMap();
		$this->contexts[$id][$owner] ??= $record->context($owner) ?? false;
	}

	/**
	 * @template T of object
	 * @param Closure(): T $create
	 * @param Closure(T, T): void $absorb
	 * @param Closure(T): void $rollback
	 * @return T
	 */
	public function participant(string $key, Closure $create, Closure $absorb, Closure $rollback): object
	{
		if (! isset($this->participants[$key])) {
			$this->participants[$key] = [
				'state' => $create(),
				'absorb' => $absorb,
				'rollback' => $rollback,
			];
		}

		/** @var T */
		return $this->participants[$key]['state'];
	}

	public function remember(Record $record): void
	{
		$id = spl_object_id($record);
		if (! isset($this->recordStates[$id])) {
			$this->records[$id] = $record;
			$this->recordStates[$id] = $record->getSharedState();
		}
	}

	public function beforeAppend(Record $record, int $collectionId): void
	{
		$recordId = spl_object_id($record);
		$key = "append:$collectionId:$recordId";
		if (! isset($this->undo[$key])) {
			$this->undo[$key] = [$collectionId, $recordId];
			$this->appendedRecords[] = $record;
		}
	}

	/**
	 * @param array<int, Record> $rows
	 * @param Closure(array<int, Record>): void $restore
	 */
	public function beforeRemoval(int $collectionId, array $rows, Closure $restore): void
	{
		$this->undo["order:$collectionId"] ??= static function () use ($restore, $rows): void {
			$restore($rows);
		};
	}

	/** @param Closure(): void $restore */
	public function beforeCoverageChange(int $collectionId, string $spec, string $tuple, Closure $restore): void
	{
		$key = "slice:$collectionId:" . strlen($spec) . ":$spec$tuple";
		$this->undo[$key] ??= $restore;
	}

	/** @param Closure(): void $restore */
	public function beforeInvalidation(int $collectionId, Closure $restore): void
	{
		$this->undo["coverage:$collectionId"] ??= $restore;
	}

	public function absorb(self $child): void
	{
		$this->contextRecords += $child->contextRecords;
		foreach ($child->contexts as $id => $owners) {
			if (! isset($this->contexts[$id])) {
				$this->contexts[$id] = $owners;

				continue;
			}
			foreach ($owners as $owner => $previous) {
				$this->contexts[$id][$owner] ??= $previous;
			}
		}
		// Union keeps the parent's earlier snapshots and appends new ones in child order.
		$this->records += $child->records;
		$this->recordStates += $child->recordStates;
		$this->undo += $child->undo;
		foreach ($child->appendedRecords as $record) {
			$this->appendedRecords[] = $record;
		}
		foreach ($child->participants as $key => $entry) {
			if (isset($this->participants[$key])) {
				($this->participants[$key]['absorb'])($this->participants[$key]['state'], $entry['state']);
			} else {
				$this->participants[$key] = $entry;
			}
		}
	}

	public function rollback(array &$collections): void
	{
		foreach ($this->contexts as $id => $owners) {
			foreach ($owners as $owner => $previous) {
				$this->contextRecords[$id]->setContext($owner, $previous === false ? null : $previous);
			}
		}
		foreach (array_reverse($this->participants) as $entry) {
			($entry['rollback'])($entry['state']);
		}
		foreach ($this->records as $id => $record) {
			$record->installState($this->recordStates[$id]);
		}
		foreach (array_reverse($this->undo, true) as $restore) {
			if (is_array($restore)) {
				unset($collections[$restore[0]][$restore[1]]);
			} else {
				$restore();
			}
		}
	}
}
