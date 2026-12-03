<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Key;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\History\FlushCapture;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\RelationPersistenceResult;

final class FlushScheduler
{
	private CommandPlanner $planner;
	private CommandValueResolver $commandValueResolver;
	private AffectedRowsValidator $affectedRows;

	public function __construct(
		private CommandExecutorInterface $executor,
		?CommandPlanner $planner = null,
		?CommandValueResolver $commandValueResolver = null,
		?AffectedRowsValidator $affectedRows = null,
	) {
		$this->planner = $planner ?? new CommandPlanner();
		$this->commandValueResolver = $commandValueResolver ?? new CommandValueResolver();
		$this->affectedRows = $affectedRows ?? new AffectedRowsValidator();
	}

	/**
	 * @param RelationPersistenceResult|list<CommandInterface> $plan
	 */
	public function run(
		RecordStateStore $states,
		RelationPersistenceResult|array $plan = [],
		bool $deferFinalizers = false,
		?FlushCapture $capture = null,
	): DeferredFlushResult {
		$results = [];
		$finalizers = [];
		$snapshot = $states->getAll();
		$pendingRecords = [];
		$deferredIdentities = [];
		$relationPlan = $plan instanceof RelationPersistenceResult ? $plan : null;
		$pendingCommands = $relationPlan !== null ? $relationPlan->getCommands() : $plan;
		$recordDependencies = $relationPlan?->getRecordDependencies() ?? [];

		foreach ($snapshot as $record) {
			$pendingRecords[$record->getStateHash()] = $record;
		}

		do {
			$progress = false;

			foreach ($pendingRecords as $stateHash => $record) {
				if ($record->isClean()) {
					unset($pendingRecords[$stateHash]);
					$progress = true;

					continue;
				}

				if ($record->isRemoved() && $record->getKey() === null) {
					$this->finalize($finalizers, static function () use ($states, $record): void {
						$states->removeState($record);
					}, $deferFinalizers);
					unset($pendingRecords[$stateHash]);
					$progress = true;

					continue;
				}

				if ($this->findPendingRecordDependency($stateHash, $pendingRecords, $recordDependencies) !== null) {
					continue;
				}

				$progress = $record->resolveValueRefs() || $progress;
				if ($this->getBlockingValueRefs($record) !== []) {
					continue;
				}

				$command = $this->planner->plan($record, $relationPlan?->getDeleteExpectation($record));

				if ($command === null) {
					if ($record->isRemoved()) {
						$this->finalize($finalizers, static function () use ($states, $record): void {
							$states->removeState($record);
						}, $deferFinalizers);
					}

					unset($pendingRecords[$stateHash]);
					$progress = true;

					continue;
				}

				$relationPlan?->onCommand($command, $record);

				$result = $this->executor->execute($command);
				$this->affectedRows->validate($command, $result);
				$results[] = $result;
				$capture?->record($command, $result, $record);

				if ($command instanceof InsertCommand || $command instanceof UpdateCommand) {
					$this->applyRecoveredValues($record, $result);
					$key = $this->getKeyIfComplete($record) ?? $record->getKey();
					if ($deferFinalizers && $key !== null) {
						$this->reserveDeferredIdentity($states, $deferredIdentities, $record, $key);
					}
					$this->finalize($finalizers, static function () use ($states, $record, $key): void {
						$record->markClean($key);
						if ($key !== null) {
							$states->indexKey($record);
						}
					}, $deferFinalizers);
					unset($pendingRecords[$stateHash]);
					$progress = true;

					continue;
				}

				if ($command instanceof DeleteCommand) {
					$key = $record->getKey();
					if ($deferFinalizers && $key !== null) {
						$deferredIdentities[$key->getHash()] = null;
					}
					$this->finalize($finalizers, static function () use ($states, $record): void {
						$states->removeState($record);
					}, $deferFinalizers);
					unset($pendingRecords[$stateHash]);
					$progress = true;
				}
			}

			foreach ($pendingCommands as $index => $command) {
				if ($command instanceof InsertCommand && $this->referencesPendingRecord($command, $pendingRecords)) {
					break;
				}

				$progress = $this->commandValueResolver->resolve($command) || $progress;

				if ($this->commandValueResolver->hasUnresolvedValueRefs($command)) {
					break;
				}

				$result = $this->executor->execute($command);
				$this->affectedRows->validate($command, $result);
				$results[] = $result;
				$capture?->record($command, $result);

				unset($pendingCommands[$index]);
				$progress = true;
			}

			$pendingCommands = array_values($pendingCommands);
		} while ($progress && ($pendingRecords !== [] || $pendingCommands !== []));

		if ($pendingRecords !== []) {
			$this->throwBlockedByDependency($pendingRecords, $recordDependencies);
		}

		if ($pendingCommands !== []) {
			$this->commandValueResolver->assertReady($pendingCommands[0]);
		}

		return new DeferredFlushResult($results, $finalizers);
	}

	/** @param array<string, RecordState> $pendingRecords */
	private function referencesPendingRecord(InsertCommand $command, array $pendingRecords): bool
	{
		foreach ($command->getValues() as $value) {
			if (! $value instanceof ValueRef) {
				continue;
			}
			foreach ($value->getSources() as ['record' => $source]) {
				if (isset($pendingRecords[$source->getStateHash()])) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, RecordState> $pending
	 * @param array<string, array<string, true>> $recordDependencies
	 */
	private function findPendingRecordDependency(
		string $stateHash,
		array $pending,
		array $recordDependencies,
	): ?RecordState {
		foreach ($recordDependencies[$stateHash] ?? [] as $beforeHash => $_) {
			if (isset($pending[$beforeHash])) {
				return $pending[$beforeHash];
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $values
	 *
	 * @return array<string, ValueRef>
	 */
	private function getUnresolvedValueRefsIn(array $values): array
	{
		$unresolved = [];
		foreach ($values as $field => $value) {
			if ($value instanceof ValueRef && ! $value->isResolved()) {
				$unresolved[(string) $field] = $value;
			}
		}

		return $unresolved;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function getIdentityValues(RecordState $record): array
	{
		$key = $record->getKey();

		return $key instanceof Key ? $key->getValues() : [];
	}

	/**
	 * @param array<string, RecordState> $pending
	 * @param array<string, array<string, true>> $recordDependencies
	 */
	private function throwBlockedByDependency(array $pending, array $recordDependencies): never
	{
		foreach ($pending as $stateHash => $record) {
			if ($this->findPendingRecordDependency($stateHash, $pending, $recordDependencies) !== null) {
				continue;
			}

			$unresolved = $this->getBlockingValueRefs($record);
			if ($unresolved !== []) {
				$this->throwUnresolvedValueRef($record, $unresolved);
			}
		}

		foreach ($pending as $stateHash => $record) {
			$before = $this->findPendingRecordDependency($stateHash, $pending, $recordDependencies);
			if ($before !== null) {
				throw new InvalidCommandException(sprintf(
					"Cannot flush collection '%s' record '%s' because it is blocked by a cyclic ordering dependency on '%s' record '%s'.",
					$record->getCollection()->getName(),
					$record->getStateHash(),
					$before->getCollection()->getName(),
					$before->getStateHash(),
				));
			}
		}

		$this->throwBlockedByUnresolvedValueRef($pending);
	}

	/**
	 * @param array<string, RecordState> $pending
	 */
	private function throwBlockedByUnresolvedValueRef(array $pending): never
	{
		foreach ($pending as $record) {
			$unresolved = $this->getBlockingValueRefs($record);
			if ($unresolved === []) {
				$unresolved = $record->getUnresolvedValueRefs();
			}

			if ($unresolved !== []) {
				$this->throwUnresolvedValueRef($record, $unresolved);
			}
		}

		throw new InvalidCommandException('Cannot flush records because pending records made no progress.');
	}

	/**
	 * @param array<string, ValueRef> $unresolved
	 */
	private function throwUnresolvedValueRef(RecordState $record, array $unresolved): never
	{
		foreach ($unresolved as $field => $ref) {
			['record' => $source, 'field' => $sourceField] = $ref->getUnresolvedSources()[0];

			throw new InvalidCommandException(sprintf(
				"Cannot flush collection '%s' record '%s' because field '%s' references unresolved value '%s.%s' on record '%s'.",
				$record->getCollection()->getName(),
				$record->getStateHash(),
				(string) $field,
				$source->getCollection()->getName(),
				$sourceField,
				$source->getStateHash(),
			));
		}

		throw new InvalidCommandException('Cannot flush records because pending records made no progress.');
	}

	/**
	 * @return array<string, ValueRef>
	 */
	private function getBlockingValueRefs(RecordState $record): array
	{
		if ($record->isNew()) {
			return $this->getUnresolvedValueRefsIn($record->getValues());
		}

		if ($record->isDirty()) {
			return $this->getUnresolvedValueRefsIn($record->getDirtyValues())
				+ $this->getUnresolvedValueRefsIn($this->getIdentityValues($record));
		}

		if ($record->isRemoved()) {
			return $this->getUnresolvedValueRefsIn($this->getIdentityValues($record));
		}

		return [];
	}

	private function applyRecoveredValues(RecordState $record, CommandResult $result): void
	{
		$generatedValues = $result->getGeneratedValues();
		if ($generatedValues !== []) {
			$record->setValues($generatedValues);
		}
	}

	private function getKeyIfComplete(RecordState $record): ?Key
	{
		$collection = $record->getCollection();
		if (! $collection->hasPrimaryKey()) {
			return null;
		}

		$values = $record->getValues();
		foreach ($collection->getPrimaryKey() as $fieldName) {
			if (! array_key_exists($fieldName, $values)) {
				return null;
			}
		}

		return $collection->getKeyFromRecord($values);
	}

	/**
	 * @param list<callable(): void> $finalizers
	 * @param callable(): void $finalizer
	 */
	private function finalize(array &$finalizers, callable $finalizer, bool $defer): void
	{
		if ($defer) {
			$finalizers[] = $finalizer;

			return;
		}

		$finalizer();
	}

	/** @param array<string, RecordState|null> $deferredIdentities */
	private function reserveDeferredIdentity(RecordStateStore $states, array &$deferredIdentities, RecordState $record, Key $key): void
	{
		$hash = $key->getHash();
		$existing = array_key_exists($hash, $deferredIdentities) ? $deferredIdentities[$hash] : $states->get($key);
		if ($existing !== null && $existing !== $record) {
			throw new StateException(sprintf("Record state store already contains a different state for key '%s'.", $hash));
		}

		$deferredIdentities[$hash] = $record;
	}
}
