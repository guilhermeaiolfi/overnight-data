<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

final class DeletionConflictRule implements PersistencePlanRuleInterface
{
	public function validate(PersistenceContext $context): void
	{
		foreach ($context->getRecords()->getAll() as $record) {
			if ($record->isRemoved() && $record->getValues() !== $context->getInitialValues($record)) {
				$this->reject($record);
			}
		}

		foreach ($context->getCommands()->getAll() as $command) {
			if (! $command instanceof InsertCommand) {
				continue;
			}

			foreach ($command->getValues() as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$source = $value->getRecord();
				if ($source->isRemoved()) {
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
