<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\ValueRef;

final class ImmutablePrimaryKeyRule implements PersistencePlanRuleInterface
{
	public function validate(PersistenceContext $context): void
	{
		foreach ($context->getRecords()->getAll() as $record) {
			$key = $record->getKey();
			if ($key === null || $record->isRemoved()) {
				continue;
			}

			foreach ($key->getValues() as $field => $keyValue) {
				if (! $record->hasValue($field)) {
					continue;
				}

				$value = $record->getValue($field);
				if ($value instanceof ValueRef && $value->isResolved()) {
					$value = $value->resolve();
				}

				if ($value !== $keyValue) {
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
