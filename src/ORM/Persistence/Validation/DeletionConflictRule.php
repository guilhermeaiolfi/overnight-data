<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RelationEffects;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;

final class DeletionConflictRule implements PersistencePlanRuleInterface
{
	public function validate(RelationEffects $effects, RecordStateStore $records): void
	{
		$relationDeletedHashes = [];
		foreach ($effects->getRemovals() as $deleted) {
			$relationDeletedHashes[$deleted->getStateHash()] = true;
		}

		foreach ($effects->getWrites() as $write) {
			$record = $write->record;
			if (isset($relationDeletedHashes[$record->getStateHash()]) || ($record->isRemoved() && ! $record->isNew() && $write->changesRecord())) {
				$this->reject($record);
			}
		}

		foreach ($effects->getCommands() as $command) {
			if (! $command instanceof InsertCommand) {
				continue;
			}

			foreach ($command->getValues() as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$source = $value->getRecord();
				$sourceHash = $source->getStateHash();
				if (isset($relationDeletedHashes[$sourceHash]) || $source->isRemoved()) {
					$this->reject($source);
				}
			}
		}
	}

	private function reject(RecordState $record): never
	{
		throw new StateException(sprintf(
			"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
			$record->getStateHash(),
			$record->getCollection()->getName(),
		));
	}
}
