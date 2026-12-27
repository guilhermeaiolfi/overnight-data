<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_reverse;
use Closure;
use function spl_object_id;
use function strlen;
use WeakMap;

/** @internal First changes in one atomic scope, in mutation order. */
final class RecordStoreJournal
{
	/** @var WeakMap<object, array<int, array{Record, ?array}>>|null */
	private ?WeakMap $contexts = null;

	public function rememberContext(Record $record, object $owner): void
	{
		$this->contexts ??= new WeakMap();
		$this->contexts[$owner] ??= [];
		$this->contexts[$owner][spl_object_id($record)] ??= [$record, $record->context($owner)];
	}

	/** @var array<int, Record> First touched records in this scope, keyed by spl_object_id. */
	private array $records = [];

	/** @var array<int, SharedState> Original SharedState for each touched record. */
	private array $recordStates = [];

	/** @var array<string, Closure(): void> */
	private array $undo = [];

	/** @var array<string, array{state: object, absorb: Closure, rollback: Closure}> */
	private array $participants = [];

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
			$this->recordStates[$id] = $record->sharedState();
		}
	}

	/** @param Closure(): void $undo */
	public function beforeAppend(int $recordId, Closure $undo): void
	{
		$this->undo["add:$recordId"] ??= $undo;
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
		if ($child->contexts !== null) {
			$this->contexts ??= new WeakMap();
			foreach ($child->contexts as $owner => $entries) {
				$this->contexts[$owner] = ($this->contexts[$owner] ?? []) + $entries;
			}
		}
		// Union keeps the parent's earlier snapshots and appends new ones in child order.
		$this->records += $child->records;
		$this->recordStates += $child->recordStates;
		$this->undo += $child->undo;
		foreach ($child->participants as $key => $entry) {
			if (isset($this->participants[$key])) {
				($this->participants[$key]['absorb'])($this->participants[$key]['state'], $entry['state']);
			} else {
				$this->participants[$key] = $entry;
			}
		}
	}

	public function rollback(): void
	{
		foreach ($this->contexts ?? [] as $owner => $entries) {
			foreach ($entries as [$record, $previous]) {
				$record->setContext($owner, $previous);
			}
		}
		foreach (array_reverse($this->participants) as $entry) {
			($entry['rollback'])($entry['state']);
		}
		foreach ($this->records as $id => $record) {
			$record->installState($this->recordStates[$id]);
		}
		foreach (array_reverse($this->undo) as $restore) {
			$restore();
		}
	}
}
