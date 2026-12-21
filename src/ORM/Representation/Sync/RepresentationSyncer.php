<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationFieldSchema;
use WeakMap;

final class RepresentationSyncer
{
	public function __construct(
		private readonly ?ConversionGateway $gateway = null,
	) {
	}

	public function plan(
		SessionContext $context,
		?object $representation = null,
	): StagedSync {
		[$states] = $this->resolveStates($context, $representation);
		$reader = new RepresentationReader($this->gateway);
		$plans = [];
		$applications = [];
		$observations = new WeakMap();
		$updatesByTarget = [];
		$conflictCount = 0;
		$firstConflictPath = '';

		foreach ($states as $rep => $state) {
			$writableFields = $state->getWritableFields();
			$paths = [];
			foreach ($writableFields as $fieldSchema) {
				$paths[] = $fieldSchema->getPath();
			}
			$currentValues = $paths === [] ? [] : $reader->readFields($rep, $paths, throwOnInvalid: true);
			$observations[$rep] = $currentValues;

			$conflictPaths = [];
			foreach ($writableFields as $fieldSchema) {
				$path = $fieldSchema->getPath();
				if (! array_key_exists($path, $currentValues) || ! $state->hasBaseline($path)) {
					continue;
				}

				$baselineValue = $state->getBaseline($path);
				$representationValue = $currentValues[$path];
				if ($representationValue === $baselineValue) {
					continue;
				}

				$record = $state->getRecordForField($fieldSchema);
				$fieldName = $fieldSchema->getFieldName();
				if (! $record->hasValue($fieldName)) {
					continue;
				}

				$recordValue = $record->getValue($fieldName);
				if ($recordValue === $state->getRecordBaseline($path) || $recordValue === $representationValue) {
					continue;
				}

				$conflictPaths[$path] = true;
				++$conflictCount;
				if ($firstConflictPath === '') {
					$firstConflictPath = $path;
				}
			}

			$plan = new SyncPlan($this->buildUpdates($state, $writableFields, $currentValues, $conflictPaths, $updatesByTarget));
			$plans[] = $plan;
			if (! $plan->isEmpty()) {
				$applications[] = [
					'plan' => $plan,
					'state' => $state,
					'values' => $currentValues,
				];
			}
		}

		if ($conflictCount > 0) {
			throw new SyncException(sprintf(
				"Cannot synchronize representation states because %d conflict(s) were detected; first conflict at path '%s'.",
				$conflictCount,
				$firstConflictPath,
			));
		}

		$recordFieldUpdates = [];
		foreach ($updatesByTarget as $update) {
			$recordFieldUpdates[$update->getRecord()->getStateHash()][$update->getField()] = $update->getValue();
		}

		return new StagedSync($plans, $applications, $recordFieldUpdates, $observations, $this->gateway ?? Mapping::getDefaultGateway());
	}

	public function sync(
		SessionContext $context,
		?object $representation = null,
	): SyncResult {
		[, $targetState] = $this->resolveStates($context, $representation);
		$staged = $this->plan($context, $representation);
		$staged->apply();

		$relationChanges = $context->getRelations()->getChanged();
		if ($targetState !== null) {
			$ownerHashes = [];
			foreach ($targetState->getUniqueRecords() as $record) {
				$ownerHashes[$record->getStateHash()] = true;
			}
			$relationChanges = array_values(array_filter(
				$relationChanges,
				static fn (RelationStateInterface $change): bool => isset($ownerHashes[$change->getOwner()->getStateHash()]),
			));
		}

		return new SyncResult($staged->getSyncPlans(), $relationChanges);
	}

	/**
	 * @return array{0: iterable<object, RepresentationState>, 1: ?RepresentationState}
	 */
	private function resolveStates(SessionContext $context, ?object $representation): array
	{
		$representations = $context->getRepresentations();
		if ($representation === null) {
			return [$representations, null];
		}

		$targetState = $representations->get($representation);
		if (! $targetState instanceof RepresentationState) {
			throw new SyncException('Cannot synchronize an untracked representation object.');
		}

		$states = new WeakMap();
		$states[$representation] = $targetState;

		return [$states, $targetState];
	}

	/**
	 * @param list<RepresentationFieldSchema> $writableFields
	 * @param array<string, mixed> $currentValues
	 * @param array<string, true> $conflictPaths
	 * @param array<string, SyncFieldUpdate> $updatesByTarget
	 *
	 * @return list<SyncFieldUpdate>
	 */
	private function buildUpdates(
		RepresentationState $state,
		array $writableFields,
		array $currentValues,
		array $conflictPaths,
		array &$updatesByTarget,
	): array {
		$updates = [];

		foreach ($writableFields as $fieldSchema) {
			$path = $fieldSchema->getPath();
			if (isset($conflictPaths[$path]) || ! array_key_exists($path, $currentValues)) {
				continue;
			}

			$record = $state->getRecordForField($fieldSchema);
			$fieldName = $fieldSchema->getFieldName();
			$currentValue = $currentValues[$path];
			if ($currentValue === $state->getBaseline($path)) {
				continue;
			}

			$target = $record->getStateHash() . "\0" . $fieldName;
			if (array_key_exists($target, $updatesByTarget) && $updatesByTarget[$target]->getValue() !== $currentValue) {
				throw new SyncException(sprintf(
					"Cannot plan sync update for path '%s' because multiple values target record field '%s'.",
					$path,
					$fieldName,
				));
			}

			$update = new SyncFieldUpdate($record, $fieldName, $currentValue, $fieldSchema);
			$updates[$target] ??= $update;
			$updatesByTarget[$target] = $update;
		}

		return array_values($updates);
	}
}
