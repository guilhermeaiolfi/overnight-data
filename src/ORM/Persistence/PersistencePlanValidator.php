<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

/**
 * Validates buffered persistence plans against conflicting writes, invalid PK
 * mutations, missing key fields, and unresolved dependency cycles.
 */
final class PersistencePlanValidator
{
	public function validate(PersistenceContext $context): void
	{
		$relationDeletedHashes = [];
		foreach ($context->getRecordRemovals() as $deleted) {
			$relationDeletedHashes[$deleted->getStateHash()] = true;
		}

		$writes = $context->getRecordWrites();
		$plannedValuesByTarget = [];

		foreach ($writes as $write) {
			$record = $write->record;
			$hash = $record->getStateHash();

			if (isset($relationDeletedHashes[$hash]) || ($record->isRemoved() && ! $record->isNew() && $write->changesRecord())) {
				throw new StateException(sprintf(
					"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
					$hash,
					$record->getCollection()->getName(),
				));
			}

			foreach ($write->values as $field => $value) {
				$key = $hash . "\0" . $field;
				if (array_key_exists($key, $plannedValuesByTarget) && ! $this->valuesAreSame($plannedValuesByTarget[$key], $value)) {
					throw new StateException(sprintf(
						"Conflicting relation writes to '%s.%s' on record '%s'.",
						$record->getCollection()->getName(),
						$field,
						$hash,
					));
				}

				$plannedValuesByTarget[$key] = $value;
			}
		}

		foreach ($context->getCommands()->getAll() as $command) {
			if (! $command instanceof InsertCommand) {
				continue;
			}

			foreach ($command->getValues() as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$source = $value->getRecord();
				$sourceHash = $source->getStateHash();
				if (isset($relationDeletedHashes[$sourceHash]) || $source->isRemoved()) {
					throw new StateException(sprintf(
						"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
						$sourceHash,
						$source->getCollection()->getName(),
					));
				}
			}
		}

		$this->validatePrimaryKeyMutations($writes);
		$this->validateDependenciesAndCycles($context, $writes);
	}

	/**
	 * @param list<PlannedRecordWrite> $writes
	 */
	private function validatePrimaryKeyMutations(array $writes): void
	{
		foreach ($writes as $write) {
			$record = $write->record;
			if ($record->isNew() || ! $record->getCollection()->hasPrimaryKey()) {
				continue;
			}

			$pkFields = array_flip($record->getCollection()->getPrimaryKey());
			foreach ($write->values as $field => $value) {
				if (! isset($pkFields[$field])) {
					continue;
				}

				if ($value instanceof ValueRef) {
					if (! $value->isResolved()) {
						throw new StateException(sprintf(
							"Cannot edit primary key field '%s.%s' on existing record via relation write.",
							$record->getCollection()->getName(),
							$field,
						));
					}

					$value = $value->resolve();
				}

				if (! $record->hasValue($field) || $record->getValue($field) !== $value) {
					throw new StateException(sprintf(
						"Cannot edit primary key field '%s.%s' on existing record via relation write.",
						$record->getCollection()->getName(),
						$field,
					));
				}
			}
		}
	}

	/**
	 * @param list<PlannedRecordWrite> $writes
	 */
	private function validateDependenciesAndCycles(PersistenceContext $context, array $writes): void
	{
		$edges = [];

		foreach ($writes as $write) {
			$targetHash = $write->record->getStateHash();
			foreach ($write->values as $field => $value) {
				if (! $value instanceof ValueRef || $value->isResolved()) {
					continue;
				}

				$source = $value->getRecord();
				if (! $source->isNew()) {
					throw new StateException(sprintf(
						"Cannot plan relation write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
						$write->record->getCollection()->getName(),
						$field,
						$source->getStateHash(),
						$source->getCollection()->getName(),
						$value->getField(),
					));
				}

				$this->addDependencyEdge($edges, $source, $write->record, $targetHash);
			}
		}

		foreach ($context->getCommands()->getAll() as $command) {
			$this->assertCommandValuesResolvable($command);
		}

		foreach ($context->getRecords()->getAll() as $record) {
			if ($record->isRemoved()) {
				continue;
			}

			$targetHash = $record->getStateHash();
			foreach ($record->getValues() as $value) {
				if ($value instanceof ValueRef && ! $value->isResolved() && $value->getRecord()->isNew()) {
					$this->addDependencyEdge($edges, $value->getRecord(), $record, $targetHash);
				}
			}
		}

		$activeHashes = [];
		foreach ($context->getRecords()->getAll() as $record) {
			if (! $record->isClean()) {
				$activeHashes[$record->getStateHash()] = true;
			}
		}
		foreach ($writes as $write) {
			if ($write->changesRecord()) {
				$activeHashes[$write->record->getStateHash()] = true;
			}
		}
		foreach ($context->getRecordRemovals() as $deleted) {
			$activeHashes[$deleted->getStateHash()] = true;
		}

		foreach ($context->getRecordDependencies() as $afterHash => $beforeHashes) {
			if (! isset($activeHashes[$afterHash])) {
				continue;
			}

			foreach ($beforeHashes as $beforeHash => $_) {
				if (! isset($activeHashes[$beforeHash]) || $beforeHash === $afterHash) {
					continue;
				}

				$edges[$beforeHash][$afterHash] = true;
			}
		}

		$visitState = [];
		foreach (array_keys($edges) as $node) {
			if (! isset($visitState[$node])) {
				$this->detectCycleFrom($node, $edges, $visitState);
			}
		}
	}

	private function assertCommandValuesResolvable(CommandInterface $command): void
	{
		$values = match (true) {
			$command instanceof InsertCommand => $command->getValues(),
			$command instanceof DeleteCommand => $command->getIdentity(),
			$command instanceof UpdateCommand => $command->getIdentity() + $command->getChanges(),
			default => [],
		};

		foreach ($values as $field => $value) {
			if (! $value instanceof ValueRef || $value->isResolved() || $value->getRecord()->isNew()) {
				continue;
			}

			$source = $value->getRecord();

			throw new StateException(sprintf(
				"Cannot plan command for '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
				$command->getCollection()->getName(),
				(string) $field,
				$source->getStateHash(),
				$source->getCollection()->getName(),
				$value->getField(),
			));
		}
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 */
	private function addDependencyEdge(
		array &$edges,
		RecordState $source,
		RecordState $target,
		string $targetHash,
	): void {
		$sourceHash = $source->getStateHash();
		if ($sourceHash === $targetHash) {
			throw new StateException(sprintf(
				"Circular unresolved key dependency on '%s' record '%s'.",
				$target->getCollection()->getName(),
				$targetHash,
			));
		}

		$edges[$sourceHash][$targetHash] = true;
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 * @param array<string, int> $visitState 1 = visiting, 2 = visited
	 */
	private function detectCycleFrom(string $node, array $edges, array &$visitState): void
	{
		$visitState[$node] = 1;
		foreach (array_keys($edges[$node] ?? []) as $next) {
			$nextState = $visitState[$next] ?? 0;
			if ($nextState === 1) {
				throw new StateException('Circular unresolved generated-key dependency detected across relation edits.');
			}
			if ($nextState === 0) {
				$this->detectCycleFrom($next, $edges, $visitState);
			}
		}
		$visitState[$node] = 2;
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
