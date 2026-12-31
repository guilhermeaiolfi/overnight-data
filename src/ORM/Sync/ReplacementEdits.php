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
	/** @var array<array-key, Record> */
	private array $targets = [];

	/** @var array<array-key, bool> */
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
			$this->targets[$target->getIdentity()] = $target;
		}
	}

	/**
	 * @param array<array-key, Record> $added
	 * @param array<array-key, Record> $removed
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
		$id = $record->getIdentity();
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
		$change = new RelationReplace($this->owner, $this->relation->getName(), array_values($this->targets), submissionPhase: $this->phase);
		$observations->recordReplacement($this->owner, $change->relation, $change->targets);

		return $change;
	}
}
