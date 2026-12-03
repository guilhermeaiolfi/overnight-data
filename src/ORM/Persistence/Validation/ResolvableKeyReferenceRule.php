<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

final class ResolvableKeyReferenceRule implements PersistencePlanRuleInterface
{
	public function validate(PersistenceContext $context): void
	{
		foreach ($context->getRecords()->getAll() as $record) {
			if ($record->isClean() || $record->isRemoved()) {
				continue;
			}

			foreach ($record->getDirtyValues() as $field => $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				foreach ($value->getUnresolvedSources() as ['record' => $source, 'field' => $sourceField]) {
					if ($this->isMissing($source, $sourceField)) {
						throw new StateException(sprintf(
							"Cannot plan relation write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
							$record->getCollection()->getName(),
							$field,
							$source->getStateHash(),
							$source->getCollection()->getName(),
							$sourceField,
						));
					}
				}
			}
		}

		foreach ($context->getCommands()->getAll() as $command) {
			$this->assertCommandValuesResolvable($command);
		}
	}

	private function assertCommandValuesResolvable(CommandInterface $command): void
	{
		$values = match (true) {
			$command instanceof InsertCommand => $command->getValues(),
			$command instanceof DeleteCommand => $command->getIdentity(),
			$command instanceof UpdateCommand => $command->getIdentity() + $command->getChanges(),
			default => [],
		};

		foreach ($values as $field => $value) {
			if (! $value instanceof ValueRef) {
				continue;
			}

			foreach ($value->getUnresolvedSources() as ['record' => $source, 'field' => $sourceField]) {
				if ($this->isMissing($source, $sourceField)) {
					throw new StateException(sprintf(
						"Cannot plan command for '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
						$command->getCollection()->getName(),
						(string) $field,
						$source->getStateHash(),
						$source->getCollection()->getName(),
						$sourceField,
					));
				}
			}
		}
	}

	private function isMissing(RecordState $record, string $field): bool
	{
		return ! $record->isNew()
			&& (! $record->hasValue($field) || ! $record->getValue($field) instanceof ValueRef);
	}
}
