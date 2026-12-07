<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Key;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\History\FlushCapture;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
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
	private array $evictedRecords = [];

	/** @var list<string> */
	private array $noOpCleanedRecords = [];

	/** @var list<CommandResult> */
	private array $commandResults = [];

	public function __construct(
		private readonly FlushPlan $plan,
		private readonly ?FlushCapture $capture = null,
		private readonly FieldGeneratorApplier $fieldGenerators = new FieldGeneratorApplier(),
		private readonly AffectedRowsValidator $affectedRows = new AffectedRowsValidator(),
	) {
		foreach ($plan->getChangeSet()->getAllRecords() as $snapshot) {
			$this->workingValues[$snapshot->getStateHash()] = $snapshot->getValues();
		}
	}

	public function execute(CommandExecutorInterface $executor): void
	{
		foreach ($this->plan->getWrites() as $write) {
			$values = $this->resolveValueMap(
				$write->values,
				$write->operation,
				$write->operation === RowEffectOperation::Insert ? 'values' : 'changes',
			);
			$uniqueIdentity = $this->resolveValueMap($write->uniqueIdentity, $write->operation, 'identity');
			$this->assertValueAgreements($write, $values, $uniqueIdentity);

			$workingSnapshot = $this->workingSnapshot($write->record);
			$command = $this->buildCommand($write, $values, $uniqueIdentity, $workingSnapshot);

			if ($command === null) {
				if ($write->record !== null) {
					$this->noOpCleanedRecords[] = $write->record->getStateHash();
				}

				continue;
			}

			$result = $executor->execute($command);
			$this->affectedRows->validate($command, $result);
			$this->commandResults[] = $result;
			$this->capture?->record($command, $result, $write->record);

			$this->recordOutcome($write, $values, $result);
		}
	}

	/**
	 * @return list<CommandResult>
	 */
	public function getCommandResults(): array
	{
		return $this->commandResults;
	}

	public function publish(SessionContext $context): void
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

		$handled = [];

		foreach ($this->writtenRecords as $hash => $values) {
			$handled[$hash] = true;
			$state = $records->getByStateHash($hash);
			if ($state === null) {
				continue;
			}

			$state->setValues($values);
			$state->markClean($this->getKeyIfComplete($state) ?? $state->getKey());
			if ($state->hasKey()) {
				$records->indexKey($state);
			}
		}

		foreach ([...$this->plan->getNoOpCleanRecords(), ...$this->noOpCleanedRecords] as $hash) {
			if (isset($handled[$hash])) {
				continue;
			}
			$handled[$hash] = true;
			$state = $records->getByStateHash($hash);
			if ($state !== null && ! $state->isRemoved()) {
				$state->markClean($this->getKeyIfComplete($state) ?? $state->getKey());
			}
		}

		foreach ($this->deletedRecords as $hash) {
			$handled[$hash] = true;
			$state = $records->getByStateHash($hash);
			if ($state !== null) {
				$state->markRemoved();
				$records->removeState($state);
			}
		}

		foreach ($this->evictedRecords as $hash) {
			$handled[$hash] = true;
			$state = $records->getByStateHash($hash);
			if ($state !== null) {
				$records->removeState($state);
			}
		}

		foreach ($this->plan->getKeylessRemovals() as $hash) {
			if (isset($handled[$hash])) {
				continue;
			}
			$state = $records->getByStateHash($hash);
			if ($state !== null) {
				$records->removeState($state);
			}
		}

		foreach ($relationStatesToClear as $relationState) {
			$relationState->clearChanges();
		}
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function resolveValueMap(array $values, RowEffectOperation $operation, string $slot): array
	{
		$resolved = [];
		foreach ($values as $field => $value) {
			$resolved[$field] = $value instanceof ValueRef
				? $this->resolveRef($value, $operation, $slot, (string) $field)
				: $value;
		}

		return $resolved;
	}

	private function resolveRef(ValueRef $ref, RowEffectOperation $operation, string $slot, string $field): mixed
	{
		$source = $ref->getRecord();
		$sourceHash = $source->getStateHash();
		$sourceField = $ref->getField();
		$values = $this->workingValues[$sourceHash] ?? null;

		if (
			$values === null
			|| ! array_key_exists($sourceField, $values)
			|| $values[$sourceField] === null
			|| $values[$sourceField] instanceof ValueRef
		) {
			throw new InvalidCommandException(sprintf(
				"Cannot execute %s command: %s field '%s' references unresolved value '%s.%s' on record '%s'.",
				ucfirst($operation->value),
				$slot,
				$field,
				$source->getCollection()->getName(),
				$sourceField,
				$sourceHash,
			));
		}

		return $values[$sourceField];
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $uniqueIdentity
	 */
	private function assertValueAgreements(PlannedWrite $write, array $values, array $uniqueIdentity): void
	{
		$slot = $write->operation === RowEffectOperation::Delete ? 'identity' : 'values';

		foreach ($write->deferredValueAgreements as $agreement) {
			$field = $agreement['field'];
			$agreed = $agreement['value'] instanceof ValueRef
				? $this->resolveRef($agreement['value'], $write->operation, $slot, $field)
				: $agreement['value'];

			$primary = match (true) {
				array_key_exists($field, $values) => $values[$field],
				array_key_exists($field, $uniqueIdentity) => $uniqueIdentity[$field],
				$write->record !== null && array_key_exists($field, $this->workingValues[$write->record->getStateHash()] ?? []) => $this->workingValues[$write->record->getStateHash()][$field],
				default => null,
			};

			if (! $this->valuesEqual($primary, $agreed)) {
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
	 */
	private function buildCommand(
		PlannedWrite $write,
		array &$values,
		array $uniqueIdentity,
		?RecordSnapshot $workingSnapshot,
	): ?CommandInterface {
		$collection = $write->collection;

		if ($write->operation === RowEffectOperation::Insert) {
			$generated = $this->fieldGenerators->generate($collection, $values, When::INSERT, $workingSnapshot);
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

			return new InsertCommand($collection, $payload, $write->expectedAffectedRows);
		}

		$identity = $write->record !== null
			? ($write->record->getKey()?->getValues() ?? [])
			: $uniqueIdentity;

		if ($write->operation === RowEffectOperation::Update) {
			$generated = $this->fieldGenerators->generate($collection, $values, When::UPDATE, $workingSnapshot);
			$values = array_replace($values, $generated);

			$changes = $values;
			foreach ($collection->getFields() as $field) {
				if (! $field->isDatabaseGenerated() || ! $field->isGeneratedWhen(When::UPDATE)) {
					continue;
				}

				unset($changes[$field->getName()]);
			}

			foreach ($identity as $idField => $idVal) {
				if (array_key_exists($idField, $changes)) {
					unset($changes[$idField]);
				}
			}

			if ($changes === []) {
				return null;
			}

			$command = new UpdateCommand($collection, $identity, $changes, $write->expectedAffectedRows);
			foreach ($write->conditions as $entry) {
				$command->addConditionWithFieldSource($entry['condition'], $entry['fieldSource']);
			}

			return $command;
		}

		$command = new DeleteCommand($collection, $identity, $write->expectedAffectedRows);
		foreach ($write->conditions as $entry) {
			$command->addConditionWithFieldSource($entry['condition'], $entry['fieldSource']);
		}

		return $command;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function recordOutcome(PlannedWrite $write, array $values, CommandResult $result): void
	{
		if ($write->record === null) {
			return;
		}

		$hash = $write->record->getStateHash();

		if ($write->operation === RowEffectOperation::Delete) {
			if ($result->getAffectedRows() > 0) {
				$this->deletedRecords[] = $hash;
				unset($this->workingValues[$hash]);
			} elseif ($write->evictOnZeroRows) {
				$this->evictedRecords[] = $hash;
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

	private function workingSnapshot(?RecordSnapshot $snapshot): ?RecordSnapshot
	{
		if ($snapshot === null) {
			return null;
		}

		$hash = $snapshot->getStateHash();

		return new RecordSnapshot(
			$snapshot->getCollection(),
			$snapshot->getKey(),
			$hash,
			$snapshot->getLifecycle(),
			$snapshot->getOriginalValues(),
			$this->workingValues[$hash] ?? $snapshot->getValues(),
		);
	}

	private function getKeyIfComplete(RecordState $record): ?Key
	{
		$collection = $record->getCollection();
		if (! $collection->hasPrimaryKey()) {
			return null;
		}

		$values = $record->getValues();
		foreach ($collection->getPrimaryKey() as $fieldName) {
			if (! array_key_exists($fieldName, $values) || $values[$fieldName] === null) {
				return null;
			}
		}

		return $collection->getKeyFromRecord($values);
	}

	private function valuesEqual(mixed $left, mixed $right): bool
	{
		if ($left instanceof DateTimeInterface && $right instanceof DateTimeInterface) {
			$utc = new DateTimeZone('UTC');
			$leftUtc = DateTimeImmutable::createFromInterface($left)->setTimezone($utc);
			$rightUtc = DateTimeImmutable::createFromInterface($right)->setTimezone($utc);

			return $leftUtc->format('Y-m-d H:i:s.u') === $rightUtc->format('Y-m-d H:i:s.u');
		}

		return $left === $right;
	}
}
