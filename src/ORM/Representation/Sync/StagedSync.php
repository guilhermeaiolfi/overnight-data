<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use Closure;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\SessionContext;
use WeakMap;

/** @internal */
final readonly class StagedSync
{
	/**
	 * @param list<SyncPlan> $plans
	 * @param list<array{plan: SyncPlan, state: RepresentationState, values: array<string, mixed>}> $applications
	 * @param array<string, array<string, mixed>> $recordFieldUpdates
	 * @param WeakMap<object, array<string, mixed>> $observations
	 * @param array<string, Closure(): void> $restoreSuppressed
	 */
	public function __construct(
		private array $plans,
		private array $applications,
		private array $recordFieldUpdates,
		private WeakMap $observations,
		private ConversionGateway $gateway,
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

	/**
	 * Apply staged sync and derived middleware updates onto live records for beforeFlush hooks.
	 * Only publication can acknowledge DTO baselines; suppressed records restore from checkpoints.
	 *
	 * @param array<string, array<string, mixed>> $derivedFieldUpdates
	 */
	public function stageForFlush(SessionContext $context, array $derivedFieldUpdates = []): self
	{
		$restore = [];
		$this->applyValues($restore);
		foreach ($derivedFieldUpdates as $hash => $values) {
			if ($values === []) {
				continue;
			}
			$record = $context->getRecords()->getByStateHash($hash);
			if ($record === null) {
				continue;
			}
			$restore[$hash] ??= $record->checkpoint();
			$record->setValues($values);
		}

		return new self($this->plans, $this->applications, [], $this->observations, $this->gateway, $restore);
	}

	public function reconciliation(): ScalarReconciliation
	{
		return new ScalarReconciliation($this->gateway, $this->observations);
	}

	/** @param array<string, int> $suppressed */
	public function restoreSuppressed(array $suppressed): void
	{
		foreach (array_intersect_key($this->restoreSuppressed, $suppressed) as $restore) {
			$restore();
		}
	}

	/** @param array<string, array<string, mixed>> $cleaned */
	public function acknowledgeNoOpValues(array $cleaned): void
	{
		if ($cleaned === []) {
			return;
		}
		foreach ($this->applications as $entry) {
			$state = $entry['state'];
			foreach ($entry['plan']->getUpdates() as $update) {
				$record = $update->getRecord();
				$field = $update->getField();
				$value = $update->getValue();
				if (array_key_exists($field, $cleaned[$record->getStateHash()] ?? []) && $cleaned[$record->getStateHash()][$field] === $value) {
					$state->acceptSyncedValues([$update->getSchema()->getPath() => $value]);
				}
			}
		}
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
	 * @internal Acknowledge observations for standalone sync without publishing to objects.
	 */
	private function acknowledgeBaselines(): void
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
				$touchedRecords[$hash] = true;
				$updatedPaths[$update->getSchema()->getPath()] = true;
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
