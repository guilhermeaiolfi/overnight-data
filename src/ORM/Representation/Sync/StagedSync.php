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
			$updates = $entry['plan']->getUpdates();
			if ($updates === []) {
				continue;
			}

			foreach ($updates as $update) {
				$update->getRecord()->setValue($update->getField(), $update->getValue());
			}
		}

		$this->acknowledgeBaselines();
	}

	/** @param array<string, true> $excludedRecordHashes */
	public function acknowledgeBaselines(array $excludedRecordHashes = []): void
	{
		foreach ($this->applications as $entry) {
			$updates = $entry['plan']->getUpdates();
			if ($updates === []) {
				continue;
			}

			$touchedRecords = [];
			$updatedPaths = [];
			foreach ($updates as $update) {
				$hash = $update->getRecord()->getStateHash();
				if (! isset($excludedRecordHashes[$hash])) {
					$touchedRecords[$hash] = true;
					$updatedPaths[$update->getSchema()->getPath()] = true;
				}
			}

			if ($touchedRecords === []) {
				continue;
			}

			$state = $entry['state'];
			$syncedValues = [];
			foreach ($entry['values'] as $path => $value) {
				$field = $state->getSchema()->getField($path);
				$record = $state->getRecordForField($field);
				$fieldName = $field->getFieldName();
				if (
					isset($touchedRecords[$record->getStateHash()])
					&& $record->hasValue($fieldName)
					&& (isset($updatedPaths[$path]) || $record->getValue($fieldName) === $value)
				) {
					$syncedValues[$path] = $value;
				}
			}

			$state->acceptSyncedValues($syncedValues);
		}
	}
}
