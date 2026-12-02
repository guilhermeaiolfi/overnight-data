<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Persistence\UpdateCommand;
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
				if (! $value instanceof ValueRef || $value->isResolved()) {
					continue;
				}

				$source = $value->getRecord();
				if (! $source->isNew()) {
					throw new StateException(sprintf(
						"Cannot plan relation write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
						$record->getCollection()->getName(),
						$field,
						$source->getStateHash(),
						$source->getCollection()->getName(),
						$value->getField(),
					));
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
			if (! $value instanceof ValueRef || $value->isResolved() || $value->getRecord()->isNew()) {
				continue;
			}

			$source = $value->getRecord();

			throw new StateException(sprintf(
				"Cannot plan command for '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
				$command->getCollection()->getName(),
				(string) $field,
				$source->getStateHash(),
				$source->getCollection()->getName(),
				$value->getField(),
			));
		}
	}
}
