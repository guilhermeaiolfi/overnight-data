<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_reverse;
use Closure;

/** @internal First changes in one atomic scope, in mutation order. */
final class RecordStoreJournal
{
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

	public function remember(string $key, Closure $restore): void
	{
		$this->undo[$key] ??= $restore;
	}

	public function absorb(self $child): void
	{
		// Union keeps the parent's earlier snapshots and appends new ones in child order.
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
		foreach (array_reverse($this->participants) as $entry) {
			($entry['rollback'])($entry['state']);
		}
		foreach (array_reverse($this->undo, true) as $restore) {
			$restore();
		}
	}
}
