<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Record\Record;
use RuntimeException;

/** @internal Local membership edits collected during a single synchronization. */
final class ReplacementEdits
{
	/** @var array<int, Record> */
	private array $targets = [];

	/** @var array<int, bool> */
	private array $edits = [];

	/** @param list<Record> $targets */
	public function __construct(
		private readonly Record $owner,
		public readonly RelationInterface $relation,
		array $targets,
		public readonly ReplacementSnapshot $snapshot,
		private readonly int $phase,
	) {
		foreach ($targets as $target) {
			$this->targets[spl_object_id($target)] = $target;
		}
	}

	/**
	 * @param array<int, Record> $added
	 * @param array<int, Record> $removed
	 */
	public function apply(array $added, array $removed): void
	{
		foreach ($removed as $record) {
			$this->edit($record, false);
		}
		foreach ($added as $record) {
			$this->edit($record, true);
		}
	}

	private function edit(Record $record, bool $present): void
	{
		$id = spl_object_id($record);
		if (isset($this->edits[$id]) && $this->edits[$id] !== $present) {
			throw new RuntimeException("Conflicting relation intents on '{$this->relation->getName()}' after replacement.");
		}
		$this->edits[$id] = $present;
		if ($present) {
			$this->targets[$id] = $record;
		} else {
			unset($this->targets[$id]);
		}
	}

	public function resolve(SyncObservationSnapshot $observations): RelationReplace
	{
		$change = new RelationReplace($this->relation->getName(), array_values($this->targets), submissionPhase: $this->phase);
		$observations->recordReplacement($this->owner, $change->relation, $change->targets);

		return $change;
	}
}
