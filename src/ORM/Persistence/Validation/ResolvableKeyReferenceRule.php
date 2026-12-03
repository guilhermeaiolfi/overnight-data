<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

final class ResolvableKeyReferenceRule implements PersistencePlanRuleInterface
{
	public function validate(PersistenceContext $context): void
	{
		foreach ($context->getRecords()->getAll() as $record) {
			if ($record->isClean()) {
				continue;
			}

			$this->assertResolvable($record, $record->getWriteIdentity());
			if (! $record->isRemoved()) {
				$this->assertResolvable($record, $record->getDirtyValues());
			}
		}
	}

	/** @param array<string, mixed> $values */
	private function assertResolvable(RecordState $record, array $values): void
	{
		foreach ($values as $field => $value) {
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

	private function isMissing(RecordState $record, string $field): bool
	{
		return ! $record->isNew()
			&& (! $record->hasValue($field) || ! $record->getValue($field) instanceof ValueRef);
	}
}
