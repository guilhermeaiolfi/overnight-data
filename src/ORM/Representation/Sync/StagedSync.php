<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use Closure;
use ON\Data\ORM\Representation\State\RepresentationState;

/** @internal */
final readonly class StagedSync
{
	/**
	 * @param list<SyncPlan> $plans
	 * @param list<array{plan: SyncPlan, state: RepresentationState, values: array<string, mixed>}> $applications
	 * @param array<string, array<string, mixed>> $recordFieldUpdates
	 * @param array<string, Closure(): void> $restoreSuppressed
	 */
	public function __construct(
		private array $plans,
		private array $applications,
		private array $recordFieldUpdates,
		private array $restoreSuppressed = [],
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
		$this->applyValues();
		$this->acknowledgeBaselines();
	}

	/** Apply once for middleware. Only publication can acknowledge DTO baselines. */
	public function stageForFlush(): self
	{
		$restore = [];
		$this->applyValues($restore);

		return new self($this->plans, $this->applications, [], $restore);
	}

	/** @param array<string, Closure(): void>|null $restore */
	private function applyValues(?array &$restore = null): void
	{
		foreach ($this->applications as $entry) {
			foreach ($entry['plan']->getUpdates() as $update) {
				$record = $update->getRecord();
				if ($restore !== null) {
					$restore[$record->getStateHash()] ??= $record->checkpoint();
				}
				$record->setValue($update->getField(), $update->getValue());
			}
		}
	}

	/**
	 * @param array<string, int> $removed
	 * @param array<string, int> $suppressed
	 */
	public function acknowledgeBaselines(array $removed = [], array $suppressed = []): void
	{
		foreach (array_intersect_key($this->restoreSuppressed, $suppressed) as $restore) {
			$restore();
		}
		foreach ($this->applications as $entry) {
			$updates = $entry['plan']->getUpdates();
			if ($updates === []) {
				continue;
			}

			$touchedRecords = [];
			$updatedPaths = [];
			foreach ($updates as $update) {
				$hash = $update->getRecord()->getStateHash();
				if (! isset($removed[$hash]) && ! isset($suppressed[$hash])) {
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
