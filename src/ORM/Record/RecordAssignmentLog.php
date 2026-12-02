<?php

declare(strict_types=1);

namespace ON\Data\ORM\Record;

use Closure;

/** @internal Collects assignments while a relation plan is being built. */
final class RecordAssignmentLog
{
	private int $source = 0;

	/** @var array<int, array{RecordState, self|null}> */
	private array $observedRecords = [];

	/** @var array<int, array{record: RecordState, fields: array<string, array<int, mixed>>}> */
	private array $assignments = [];

	public function nextSource(): void
	{
		++$this->source;
	}

	public function observe(RecordState $record): void
	{
		$id = spl_object_id($record);
		if (! isset($this->observedRecords[$id])) {
			$this->observedRecords[$id] = [$record, $record->swapAssignmentLog($this)];
		}
	}

	public function release(): void
	{
		foreach ($this->observedRecords as [$record, $previous]) {
			$record->swapAssignmentLog($previous);
		}
		$this->observedRecords = [];
	}

	public function record(RecordState $record, string $field, mixed $value): void
	{
		$id = spl_object_id($record);
		$this->assignments[$id]['record'] = $record;
		$this->assignments[$id]['fields'][$field][$this->source] = $value;
	}

	/** @return iterable<array{record: RecordState, fields: array<string, array<int, mixed>>}> */
	public function getAssignments(): iterable
	{
		return $this->assignments;
	}

	/** @return Closure(): void */
	public function checkpoint(): Closure
	{
		$assignments = $this->assignments;

		return function () use ($assignments): void {
			$this->assignments = $assignments;
		};
	}
}
