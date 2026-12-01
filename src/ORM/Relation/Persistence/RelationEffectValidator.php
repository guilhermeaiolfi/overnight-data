<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\SessionContext;

/**
 * Validates cross-owner conflicts, existing-record primary-key mutations,
 * missing non-PK join fields, and unresolved generated-key cycles.
 */
final class RelationEffectValidator
{
	/**
	 * @param list<RelationPlannedEffects> $effectsList
	 */
	public function validate(SessionContext $context, array $effectsList): void
	{
		$relationDeletedHashes = [];
		foreach ($effectsList as $effects) {
			foreach ($effects->deletedRecords as $deleted) {
				$relationDeletedHashes[$deleted->getStateHash()] = true;
			}
		}

		$writes = [];
		$plannedValuesByTarget = [];

		foreach ($effectsList as $effects) {
			foreach ($effects->recordWrites as $write) {
				$writes[] = $write;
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
		}

		$this->validatePrimaryKeyMutations($writes);
		$this->validateNoUnresolvedKeyCycles($context, $effectsList, $writes);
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
	 * @param list<RelationPlannedEffects> $effectsList
	 * @param list<PlannedRecordWrite> $writes
	 */
	private function validateNoUnresolvedKeyCycles(
		SessionContext $context,
		array $effectsList,
		array $writes,
	): void {
		$edges = [];

		foreach ($writes as $write) {
			$targetHash = $write->record->getStateHash();
			foreach ($write->values as $field => $value) {
				if ($value instanceof ValueRef && ! $value->isResolved()) {
					$source = $value->getRecord();
					$this->assertNewSource($value, $field, $write->record);
					$this->addDependencyEdge($edges, $source, $write->record, $targetHash);
				}
			}
		}

		foreach ($effectsList as $effects) {
			foreach ($effects->throughInserts as $insert) {
				$this->assertThroughValuesResolvable($insert->getValues(), $insert->getCollection()->getName());
			}
			foreach ($effects->throughDeletes as $delete) {
				$this->assertThroughValuesResolvable($delete->getIdentity(), $delete->getCollection()->getName());
			}
		}

		foreach ($context->getRecords()->getAll() as $record) {
			$targetHash = $record->getStateHash();
			foreach ($record->getValues() as $value) {
				if ($value instanceof ValueRef && ! $value->isResolved()) {
					$source = $value->getRecord();
					if ($source->isNew()) {
						$this->addDependencyEdge($edges, $source, $record, $targetHash);
					}
				}
			}
		}

		$visitState = [];
		foreach (array_keys($edges) as $node) {
			if (! isset($visitState[$node])) {
				$this->detectCycleFrom($node, $edges, $visitState);
			}
		}
	}

	private function assertNewSource(ValueRef $ref, string $targetField, RecordState $target): void
	{
		$source = $ref->getRecord();
		if ($source->isNew()) {
			return;
		}

		throw new StateException(sprintf(
			"Cannot plan relation write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
			$target->getCollection()->getName(),
			$targetField,
			$source->getStateHash(),
			$source->getCollection()->getName(),
			$ref->getField(),
		));
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function assertThroughValuesResolvable(array $values, string $throughCollection): void
	{
		foreach ($values as $field => $value) {
			if ($value instanceof ValueRef && ! $value->isResolved() && ! $value->getRecord()->isNew()) {
				$source = $value->getRecord();

				throw new StateException(sprintf(
					"Cannot plan through command for '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
					$throughCollection,
					$field,
					$source->getStateHash(),
					$source->getCollection()->getName(),
					$value->getField(),
				));
			}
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
