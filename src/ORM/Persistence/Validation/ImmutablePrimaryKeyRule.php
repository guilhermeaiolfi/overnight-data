<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RelationEffects;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;

final class ImmutablePrimaryKeyRule implements PersistencePlanRuleInterface
{
	public function validate(RelationEffects $effects, RecordStateStore $records): void
	{
		foreach ($effects->getWrites() as $write) {
			$record = $write->record;
			if ($record->isNew() || ! $record->getCollection()->hasPrimaryKey()) {
				continue;
			}

			$pkFields = array_flip($record->getCollection()->getPrimaryKey());
			foreach ($write->values as $field => $value) {
				if (! isset($pkFields[$field])) {
					continue;
				}

				if ($value instanceof ValueRef && $value->isResolved()) {
					$value = $value->resolve();
				}

				if ($value instanceof ValueRef || ! $record->hasValue($field) || $record->getValue($field) !== $value) {
					throw new StateException(sprintf(
						"Cannot edit primary key field '%s.%s' on existing record via relation write.",
						$record->getCollection()->getName(),
						$field,
					));
				}
			}
		}
	}
}
