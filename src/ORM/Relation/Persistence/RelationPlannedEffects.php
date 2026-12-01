<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;

/**
 * Planned mutations computed for a single changed relation state.
 */
final readonly class RelationPlannedEffects
{
	/**
	 * @param list<PlannedRecordWrite> $recordWrites
	 * @param list<RecordState> $deletedRecords
	 * @param list<InsertCommand> $throughInserts
	 * @param list<DeleteCommand> $throughDeletes
	 * @param list<array{0: RecordState, 1: RecordState}> $recordDependencies Pairs of [$before, $after]
	 */
	public function __construct(
		public array $recordWrites = [],
		public array $deletedRecords = [],
		public array $throughInserts = [],
		public array $throughDeletes = [],
		public array $recordDependencies = [],
	) {
	}

	public function applyTo(PersistenceContext $context): void
	{
		foreach ($this->recordWrites as $write) {
			$write->record->setValues($write->values);
		}

		foreach ($this->deletedRecords as $record) {
			if (! $record->isRemoved()) {
				$record->markRemoved();
			}
		}

		$commands = $context->getCommands();
		foreach ($this->throughInserts as $insert) {
			$commands->add($insert);
		}

		foreach ($this->throughDeletes as $delete) {
			$commands->add($delete);
		}

		foreach ($this->recordDependencies as [$before, $after]) {
			$context->requireRecordOrder($before, $after);
		}
	}
}
