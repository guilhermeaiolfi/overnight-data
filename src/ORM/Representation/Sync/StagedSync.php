<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\ORM\Representation\State\RepresentationState;

/** @internal */
final readonly class StagedSync
{
	/**
	 * @param list<SyncPlan> $plans
	 * @param list<array{plan: SyncPlan, state: RepresentationState, values: array<string, mixed>}> $applications
	 * @param array<string, array<string, mixed>> $recordFieldUpdates
	 */
	public function __construct(
		private array $plans,
		private array $applications,
		private array $recordFieldUpdates,
	) {
	}

	/** @return list<SyncPlan> */
	public function getSyncPlans(): array
	{
		return $this->plans;
	}

	/** @return array<string, array<string, mixed>> */
	public function getRecordFieldUpdates(): array
	{
		return $this->recordFieldUpdates;
	}

	public function apply(): void
	{
		foreach ($this->applications as $entry) {
			$this->applyPlan($entry['plan'], $entry['state'], $entry['values']);
		}
	}

	/** @param array<string, mixed> $currentValues */
	private function applyPlan(SyncPlan $plan, RepresentationState $state, array $currentValues): void
	{
		$updates = $plan->getUpdates();
		if ($updates === []) {
			return;
		}

		$touchedRecords = [];
		foreach ($updates as $update) {
			$record = $update->getRecord();
			$record->setValue($update->getField(), $update->getValue());
			$touchedRecords[$record->getStateHash()] = true;
		}

		$syncedValues = [];
		foreach ($currentValues as $path => $value) {
			$field = $state->getSchema()->getField($path);
			$record = $state->getRecordForField($field);
			$fieldName = $field->getFieldName();
			if (isset($touchedRecords[$record->getStateHash()]) && $record->hasValue($fieldName) && $record->getValue($fieldName) === $value) {
				$syncedValues[$path] = $value;
			}
		}

		$state->acceptSyncedValues($syncedValues);
	}
}
