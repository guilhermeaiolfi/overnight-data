<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Internal;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Key;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\FlushObserverInterface;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\StagedSync;
use ON\Data\ORM\SessionContext;

/**
 * Isolated per-attempt flush workspace holding resolved values and execution
 * results inside one transaction, publishing to the session only after commit.
 *
 * @internal
 */
final class FlushAttempt
{
	/** @var array<string, array<string, mixed>> */
	private array $workingValues = [];

	/** @var array<string, array<string, mixed>> */
	private array $writtenRecords = [];

	/** @var list<string> */
	private array $deletedRecords = [];

	/** @var list<string> */
	private array $evictedOnSkippedUpdate = [];

	/** @var list<string> */
	private array $noOpCleanedRecords = [];

	/** @var list<ExecutedWrite> */
	private array $executedWrites = [];

	public function __construct(
		private readonly FlushPlan $plan,
		private readonly ?FlushObserverInterface $observer = null,
		private readonly FieldGeneratorApplier $fieldGenerators = new FieldGeneratorApplier(),
	) {
		$suppressedHashes = array_flip($plan->getSuppressedRecords());
		foreach ($plan->getChangeSet()->getAllRecords() as $snapshot) {
			$hash = $snapshot->getStateHash();
			$this->workingValues[$hash] = isset($suppressedHashes[$hash])
				? ($snapshot->isNew() ? [] : $snapshot->getOriginalValues())
				: $snapshot->getValues();
		}
	}

	public function execute(CommandExecutorInterface $executor): void
	{
		foreach ($this->plan->getWrites() as $write) {
			$values = $this->resolveValueMap(
				$write->values,
				$write,
				$write->operation === RowEffectOperation::Insert ? 'values' : 'changes',
			);
			$uniqueIdentity = $this->resolveValueMap($write->uniqueIdentity, $write, 'identity');
			$this->assertValueAgreements($write, $values, $uniqueIdentity);

			$existingValues = $write->record !== null
				? ($this->workingValues[$write->record->getStateHash()] ?? $write->record->getValues())
				: [];
			$originalValues = $write->record?->getOriginalValues() ?? [];
			[$command, $phpGenerated] = $this->buildCommand($write, $values, $uniqueIdentity, $existingValues, $originalValues);

			if ($command === null) {
				if ($write->record !== null) {
					$this->noOpCleanedRecords[] = $write->record->getStateHash();
				}

				continue;
			}

			$result = $executor->execute($command);
			$command->assertAffectedRows($result);
			$receipt = $this->buildReceipt($write, $command, $result, $uniqueIdentity, $phpGenerated);
			$this->executedWrites[] = $receipt;
			$this->observer?->recordExecutedWrite($receipt);

			$this->recordOutcome($write, $values, $result);
		}
	}

	public function validatePublication(SessionContext $context): void
	{
		$records = $context->getRecords();
		$removedHashes = array_flip([
			...$this->deletedRecords,
			...$this->evictedOnSkippedUpdate,
			...$this->plan->getKeylessRemovals(),
		]);

		/** @var array<string, string> $claimedKeys */
		$claimedKeys = [];

		foreach ($this->writtenRecords as $hash => $values) {
			$state = $records->getByStateHash($hash);
			if ($state === null) {
				continue;
			}

			$nextKey = $this->getKeyIfComplete($state->getCollection(), $values) ?? $state->getKey();
			if (! $nextKey instanceof Key) {
				continue;
			}

			$keyHash = $nextKey->getHash();
			if (isset($claimedKeys[$keyHash]) && $claimedKeys[$keyHash] !== $hash) {
				throw new StateException(sprintf("Record state store already contains a different state for key '%s'.", $keyHash));
			}

			$existing = $records->getByKey($nextKey);
			if ($existing instanceof RecordState && $existing !== $state && ! isset($removedHashes[$existing->getStateHash()])) {
				throw new StateException(sprintf("Record state store already contains a different state for key '%s'.", $keyHash));
			}

			$claimedKeys[$keyHash] = $hash;
		}
	}

	/**
	 * @return list<ExecutedWrite>
	 */
	public function getExecutedWrites(): array
	{
		return $this->executedWrites;
	}

	public function publish(SessionContext $context, ?StagedSync $stagedSync = null): void
	{
		$records = $context->getRecords();
		$relations = $context->getRelations();

		$relationStatesToClear = [];
		foreach ($this->plan->getChangeSet()->getRelationChanges() as $change) {
			$ownerState = $records->getByStateHash($change->getOwner()->getStateHash());
			if ($ownerState === null) {
				continue;
			}

			$relationState = $relations->get($ownerState, $change->getRelationName());
			if ($relationState !== null) {
				$relationStatesToClear[] = $relationState;
			}
		}

		$confirmedDeletedHashes = array_flip([
			...$this->deletedRecords,
			...$this->plan->getKeylessRemovals(),
		]);
		$evictedHashes = array_flip($this->evictedOnSkippedUpdate);
		$allRemovedHashes = $confirmedDeletedHashes + $evictedHashes;

		foreach ($this->deletedRecords as $hash) {
			$state = $records->getByStateHash($hash);
			if ($state !== null) {
				$state->markRemoved();
				$records->removeState($state);
			}
		}

		foreach ([...$this->evictedOnSkippedUpdate, ...$this->plan->getKeylessRemovals()] as $hash) {
			$state = $records->getByStateHash($hash);
			if ($state !== null) {
				$records->removeState($state);
			}
		}

		$handled = [];

		foreach ($this->writtenRecords as $hash => $values) {
			$handled[$hash] = true;
			$state = $records->getByStateHash($hash);
			if ($state === null) {
				continue;
			}

			$state->setValues($values);
			$state->markClean($this->getKeyIfComplete($state->getCollection(), $state->getValues()) ?? $state->getKey());
			if ($state->hasKey()) {
				$records->indexKey($state);
			}
		}

		$suppressedHashes = array_flip($this->plan->getSuppressedRecords());
		$cleaned = [];

		foreach ([...$this->plan->getNoOpCleanRecords(), ...$this->noOpCleanedRecords] as $hash) {
			if (isset($handled[$hash]) || isset($allRemovedHashes[$hash]) || isset($suppressedHashes[$hash])) {
				continue;
			}
			$handled[$hash] = true;
			$state = $records->getByStateHash($hash);
			if ($state !== null && ! $state->isRemoved()) {
				$snapshot = $this->plan->getChangeSet()->getRecord($hash);
				if ($snapshot !== null) {
					$state->setValues($snapshot->getValues());
				}
				$cleaned[$hash] = $state->getOriginalValues();
				$state->markClean($this->getKeyIfComplete($state->getCollection(), $state->getValues()) ?? $state->getKey());
			}
		}

		foreach ($relationStatesToClear as $relationState) {
			if (isset($allRemovedHashes[$relationState->getOwner()->getStateHash()])) {
				continue;
			}

			$relationState->clearChanges();
		}

		$stagedSync?->restoreSuppressed($suppressedHashes);
		$stagedSync?->acknowledgeNoOpValues($cleaned);

		if ($allRemovedHashes === []) {
			return;
		}

		$representations = $context->getRepresentations();
		$staleRepresentations = [];
		foreach ($representations->getAll() as $representation => $representationState) {
			foreach ($representationState->getUniqueRecords() as $recordState) {
				if (isset($allRemovedHashes[$recordState->getStateHash()])) {
					$staleRepresentations[] = $representation;

					break;
				}
			}
		}
		foreach ($staleRepresentations as $representation) {
			$representations->remove($representation);
		}

		foreach ($relations->getAll() as $relationState) {
			$owner = $relationState->getOwner();
			if (isset($allRemovedHashes[$owner->getStateHash()])) {
				$relations->remove($owner, $relationState->getRelationName());

				continue;
			}

			if ($relationState instanceof ToManyRelationState || $relationState instanceof ToOneRelationState) {
				if ($confirmedDeletedHashes !== []) {
					$relationState->purgeRecords($confirmedDeletedHashes, false);
				}
				if ($evictedHashes !== []) {
					$relationState->purgeRecords($evictedHashes, true);
				}
			}
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function resolveValueMap(array $values, RowEffect $write, string $slot): array
	{
		$resolved = [];
		foreach ($values as $field => $value) {
			$resolved[$field] = $value instanceof ValueRef
				? $this->resolveRef($value, $write, $slot, (string) $field)
				: $value;
		}

		return $resolved;
	}

	/**
	 * @param array<string, true> $visiting
	 */
	private function resolveRef(
		ValueRef $ref,
		RowEffect $write,
		string $slot,
		string $field,
		array $visiting = [],
	): mixed {
		$source = $ref->getRecord();
		$sourceHash = $source->getStateHash();
		$sourceField = $ref->getField();
		$visitKey = $sourceHash . "\0" . $sourceField;

		if (isset($visiting[$visitKey])) {
			throw $this->unresolvedValueException($write->operation, $slot, $field, $source, $sourceHash, $sourceField);
		}
		$visiting[$visitKey] = true;

		if (
			$write->record !== null
			&& $sourceHash === $write->record->getStateHash()
			&& array_key_exists($sourceField, $write->values)
		) {
			$candidate = $write->values[$sourceField];
			if ($candidate === null) {
				throw $this->unresolvedValueException($write->operation, $slot, $field, $source, $sourceHash, $sourceField);
			}
			if ($candidate instanceof ValueRef) {
				return $this->resolveRef($candidate, $write, $slot, $sourceField, $visiting);
			}

			return $candidate;
		}

		$values = $this->workingValues[$sourceHash] ?? null;

		if (
			$values === null
			|| ! array_key_exists($sourceField, $values)
			|| $values[$sourceField] === null
			|| $values[$sourceField] instanceof ValueRef
		) {
			throw $this->unresolvedValueException($write->operation, $slot, $field, $source, $sourceHash, $sourceField);
		}

		return $values[$sourceField];
	}

	private function unresolvedValueException(
		RowEffectOperation $operation,
		string $slot,
		string $field,
		RecordSnapshot $source,
		string $sourceHash,
		string $sourceField,
	): InvalidCommandException {
		return new InvalidCommandException(sprintf(
			"Cannot execute %s command: %s field '%s' references unresolved value '%s.%s' on record '%s'.",
			ucfirst($operation->value),
			$slot,
			$field,
			$source->getCollection()->getName(),
			$sourceField,
			$sourceHash,
		));
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $uniqueIdentity
	 */
	private function assertValueAgreements(RowEffect $write, array $values, array $uniqueIdentity): void
	{
		$slot = $write->operation === RowEffectOperation::Delete ? 'identity' : 'values';

		foreach ($write->valueAgreements as $agreement) {
			$field = $agreement['field'];
			$agreed = $agreement['value'] instanceof ValueRef
				? $this->resolveRef($agreement['value'], $write, $slot, $field)
				: $agreement['value'];

			$primary = match (true) {
				array_key_exists($field, $values) => $values[$field],
				array_key_exists($field, $uniqueIdentity) => $uniqueIdentity[$field],
				$write->record !== null && array_key_exists($field, $this->workingValues[$write->record->getStateHash()] ?? []) => $this->workingValues[$write->record->getStateHash()][$field],
				default => null,
			};

			if ($primary !== $agreed) {
				throw new RelationPersistenceException(sprintf(
					"Conflicting values for shared field '%s.%s': endpoint values do not match.",
					$write->collection->getName(),
					$field,
				));
			}
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, mixed> $existingValues
	 * @param array<string, mixed> $originalValues
	 * @return array{0: ?RowCommand, 1: array<string, mixed>}
	 */
	private function buildCommand(
		RowEffect $write,
		array &$values,
		array $uniqueIdentity,
		array $existingValues,
		array $originalValues,
	): array {
		$collection = $write->collection;

		if ($write->operation === RowEffectOperation::Insert) {
			$generated = $this->fieldGenerators->generate($collection, $values, When::INSERT, $existingValues, $originalValues);
			$values = array_replace($values, $generated);

			$payload = $values;
			foreach ($collection->getFields() as $field) {
				if (! $field->isDatabaseGenerated() || ! $field->isGeneratedWhen(When::INSERT)) {
					continue;
				}

				$fieldName = $field->getName();
				if (array_key_exists($fieldName, $payload) && $payload[$fieldName] === null) {
					unset($payload[$fieldName]);
				}
			}

			return [new InsertCommand($collection, $payload, $write->expectedAffectedRows), $generated];
		}

		$identity = $write->record !== null
			? ($write->record->getKey()?->getValues() ?? [])
			: $uniqueIdentity;

		if ($write->operation === RowEffectOperation::Update) {
			$generated = $this->fieldGenerators->generate($collection, $values, When::UPDATE, $existingValues, $originalValues);
			$values = array_replace($values, $generated);

			$changes = $values;
			foreach ($collection->getFields() as $field) {
				if (! $field->isDatabaseGenerated() || ! $field->isGeneratedWhen(When::UPDATE)) {
					continue;
				}

				unset($changes[$field->getName()]);
			}

			if ($collection->hasPrimaryKey()) {
				foreach ($collection->getPrimaryKey() as $pkField) {
					unset($changes[$pkField]);
				}
			}

			if ($changes === []) {
				if ($write->removesRecord) {
					throw new InvalidCommandException(sprintf(
						"Removing update for collection '%s' has no writable field changes left to execute.",
						$collection->getName(),
					));
				}

				return [null, $generated];
			}

			return [
				new UpdateCommand(
					$collection,
					$identity,
					$changes,
					$write->expectedAffectedRows,
					$write->conditions,
					$write->getFieldSource(),
				),
				$generated,
			];
		}

		return [
			new DeleteCommand(
				$collection,
				$identity,
				$write->expectedAffectedRows,
				$write->conditions,
				$write->getFieldSource(),
			),
			[],
		];
	}

	/**
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, mixed> $phpGenerated
	 */
	private function buildReceipt(
		RowEffect $write,
		RowCommand $command,
		CommandResult $result,
		array $uniqueIdentity,
		array $phpGenerated,
	): ExecutedWrite {
		$applied = $result->getAffectedRows() > 0;
		$dbGenerated = $result->getGeneratedValues();

		if ($command instanceof InsertCommand) {
			$receiptValues = $applied ? array_replace($command->getValues(), $dbGenerated) : [];
			$generatedValues = $applied ? array_replace($phpGenerated, $dbGenerated) : [];
			$identity = $uniqueIdentity;

			if ($applied) {
				$resolvedKey = $this->getKeyIfComplete($write->collection, $receiptValues);
				if ($resolvedKey instanceof Key) {
					$identity = $resolvedKey->getValues();
				}
			}

			return new ExecutedWrite(
				$write->operation,
				$write->collection,
				$write->record,
				$identity,
				$uniqueIdentity,
				$receiptValues,
				$generatedValues,
				$command,
				$result,
				$write->removesRecord,
				$write->relationOwnerHash,
			);
		}

		if ($command instanceof UpdateCommand) {
			$receiptValues = $applied ? array_replace($command->getChanges(), $dbGenerated) : [];
			$generatedValues = $applied ? array_replace($phpGenerated, $dbGenerated) : [];

			return new ExecutedWrite(
				$write->operation,
				$write->collection,
				$write->record,
				$command->getIdentity(),
				$uniqueIdentity,
				$receiptValues,
				$generatedValues,
				$command,
				$result,
				$write->removesRecord,
				$write->relationOwnerHash,
			);
		}

		assert($command instanceof DeleteCommand);

		return new ExecutedWrite(
			$write->operation,
			$write->collection,
			$write->record,
			$command->getIdentity(),
			$uniqueIdentity,
			[],
			[],
			$command,
			$result,
			$write->removesRecord,
			$write->relationOwnerHash,
		);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function recordOutcome(RowEffect $write, array $values, CommandResult $result): void
	{
		if ($write->record === null) {
			return;
		}

		$hash = $write->record->getStateHash();

		if ($result->getAffectedRows() === 0) {
			if ($write->operation === RowEffectOperation::Update) {
				$this->evictedOnSkippedUpdate[] = $hash;
				unset($this->workingValues[$hash]);
			}

			return;
		}

		if ($write->removesRecord) {
			if ($result->getAffectedRows() > 0) {
				$this->deletedRecords[] = $hash;
				unset($this->workingValues[$hash]);
			}

			return;
		}

		$merged = array_replace(
			$this->workingValues[$hash] ?? [],
			$values,
			$result->getGeneratedValues(),
		);
		$this->workingValues[$hash] = $merged;
		$this->writtenRecords[$hash] = $merged;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function getKeyIfComplete(CollectionInterface $collection, array $values): ?Key
	{
		if (! $collection->hasPrimaryKey()) {
			return null;
		}

		foreach ($collection->getPrimaryKey() as $fieldName) {
			if (! array_key_exists($fieldName, $values) || $values[$fieldName] === null) {
				return null;
			}
		}

		return $collection->getKeyFromRecord($values);
	}
}
