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

			if ($record->isNew()) {
				$this->assertReferencesToActiveRecords($record->getValues());
			}
		}

		foreach ($context->getCommands()->getAll() as $command) {
			if (! $command instanceof InsertCommand) {
				continue;
			}

			$this->assertReferencesToActiveRecords($command->getValues());
		}
	}

	/** @param array<string, mixed> $values */
	private function assertReferencesToActiveRecords(array $values): void
	{
		foreach ($values as $value) {
			if (! $value instanceof ValueRef) {
				continue;
			}
			foreach ($value->getSources() as ['record' => $source]) {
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
