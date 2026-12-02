<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RelationEffects;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;

final class ConflictingRecordWritesRule implements PersistencePlanRuleInterface
{
	public function validate(RelationEffects $effects, RecordStateStore $records): void
	{
		$plannedValuesByTarget = [];

		foreach ($effects->getWrites() as $write) {
			$record = $write->record;
			$hash = $record->getStateHash();

			foreach ($write->values as $field => $value) {
				$key = $hash . "\0" . $field;
				if (array_key_exists($key, $plannedValuesByTarget) && ! $this->valuesAreSame($plannedValuesByTarget[$key], $value)) {
					throw new StateException(sprintf(
						"Conflicting relation writes to '%s.%s' on record '%s'.",
						$record->getCollection()->getName(),
						$field,
						$hash,
					));
				}

				$plannedValuesByTarget[$key] = $value;
			}
		}
	}

	private function valuesAreSame(mixed $left, mixed $right): bool
	{
		if ($left instanceof ValueRef && $left->isResolved()) {
			$left = $left->resolve();
		}
		if ($right instanceof ValueRef && $right->isResolved()) {
			$right = $right->resolve();
		}

		if ($left instanceof ValueRef && $right instanceof ValueRef) {
			return $left->equals($right);
		}

		return $left === $right;
	}
}
