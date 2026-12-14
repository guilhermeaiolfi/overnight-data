<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;

final class DeletionConflictRule implements FlushPlanRuleInterface
{
	public function validate(FlushPlan $plan): void
	{
		/** @var array<string, true> $deletedHashes */
		$deletedHashes = array_flip($plan->getKeylessRemovals());

		foreach ($plan->getWrites() as $write) {
			if (($write->operation === RowEffectOperation::Delete || $write->removesRecord) && $write->record !== null) {
				$deletedHashes[$write->record->getStateHash()] = true;
			}
		}

		foreach ($plan->getWrites() as $write) {
			if ($write->removesRecord || ($write->operation !== RowEffectOperation::Insert && $write->operation !== RowEffectOperation::Update)) {
				continue;
			}

			foreach ($this->collectReferencedValues($write->values, $write->uniqueIdentity, $write->deferredValueAgreements) as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$source = $value->getRecord();
				$sourceHash = $source->getStateHash();
				if ($source->isRemoved() || isset($deletedHashes[$sourceHash])) {
					throw new StateException(sprintf(
						"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
						$sourceHash,
						$source->getCollection()->getName(),
					));
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $uniqueIdentity
	 * @param list<array{field: string, value: mixed}> $deferredValueAgreements
	 * @return list<mixed>
	 */
	private function collectReferencedValues(array $values, array $uniqueIdentity, array $deferredValueAgreements): array
	{
		$all = [...array_values($values), ...array_values($uniqueIdentity)];
		foreach ($deferredValueAgreements as $agreement) {
			$all[] = $agreement['value'];
		}

		return $all;
	}
}
