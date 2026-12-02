<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\ValueRef;

final class ConflictingRecordWritesRule implements PersistencePlanRuleInterface
{
	public function validate(PersistenceContext $context): void
	{
		$records = $context->getRecords();
		$assignments = $records->getAssignmentLog()?->getAssignments() ?? [];
		foreach ($assignments as ['record' => $record, 'fields' => $fields]) {
			$hash = $record->getStateHash();
			if ($records->getByStateHash($hash) !== $record) {
				continue;
			}

			foreach ($fields as $field => $values) {
				if (count($values) < 2) {
					continue;
				}

				$first = reset($values);
				foreach ($values as $value) {
					if (! $this->valuesAreSame($first, $value)) {
						throw new StateException(sprintf(
							"Conflicting relation writes to '%s.%s' on record '%s'.",
							$record->getCollection()->getName(),
							$field,
							$hash,
						));
					}
				}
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
