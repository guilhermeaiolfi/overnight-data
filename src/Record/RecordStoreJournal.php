<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_reverse;
use Closure;
use function spl_object_id;
use function strlen;

/** @internal First changes in one atomic scope, in mutation order. */
final class RecordStoreJournal
{
	/** @var array<int|string, Closure(): void> */
	private array $undo = [];

	public function remember(Record $record): void
	{
		$this->undo[spl_object_id($record)] ??= $record->checkpoint();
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
		// Union keeps the parent's earlier checkpoints and appends new ones in child order.
		$this->undo += $child->undo;
	}

	public function rollback(): void
	{
		foreach (array_reverse($this->undo) as $restore) {
			$restore();
		}
	}
}
