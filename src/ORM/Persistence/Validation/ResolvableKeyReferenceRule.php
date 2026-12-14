<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\PlannedWrite;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;

final class ResolvableKeyReferenceRule implements FlushPlanRuleInterface
{
	public function validate(FlushPlan $plan): void
	{
		$changeSet = $plan->getChangeSet();
		$suppressedHashes = array_flip($plan->getSuppressedRecords());

		/** @var array<string, PlannedWrite> $activeWritesByHash */
		$activeWritesByHash = [];
		foreach ($plan->getWrites() as $write) {
			if ($write->record !== null) {
				$activeWritesByHash[$write->record->getStateHash()] = $write;
			}
		}

		foreach ($plan->getWrites() as $write) {
			foreach ([$write->values, $write->uniqueIdentity] as $map) {
				foreach ($map as $field => $value) {
					if ($value instanceof ValueRef) {
						$this->assertValueRefValid($write->collection, (string) $field, $value, $changeSet, $activeWritesByHash, $suppressedHashes);
					}
				}
			}

			foreach ($write->deferredValueAgreements as $agreement) {
				if ($agreement['value'] instanceof ValueRef) {
					$this->assertValueRefValid($write->collection, $agreement['field'], $agreement['value'], $changeSet, $activeWritesByHash, $suppressedHashes);
				}
			}
		}
	}

	/**
	 * @param array<string, PlannedWrite> $activeWritesByHash
	 * @param array<string, int> $suppressedHashes
	 */
	private function assertValueRefValid(
		CollectionInterface $targetCollection,
		string $targetField,
		ValueRef $ref,
		ChangeSet $changeSet,
		array $activeWritesByHash,
		array $suppressedHashes,
	): void {
		$source = $ref->getRecord();
		$sourceHash = $source->getStateHash();
		$sourceField = $ref->getField();

		if ($changeSet->getRecord($sourceHash) !== $source) {
			throw new StateException(sprintf(
				"Cannot plan write to '%s.%s': referenced record '%s' in collection '%s' is not managed by the ChangeSet.",
				$targetCollection->getName(),
				$targetField,
				$sourceHash,
				$source->getCollection()->getName(),
			));
		}

		if ($source->isNew()) {
			$sourceWrite = $activeWritesByHash[$sourceHash] ?? null;
			if ($sourceWrite !== null && $sourceWrite->operation === RowEffectOperation::Insert) {
				return;
			}

			throw new StateException(sprintf(
				"Cannot plan write to '%s.%s': new record '%s' in collection '%s' has no active insert to resolve field '%s'.",
				$targetCollection->getName(),
				$targetField,
				$sourceHash,
				$source->getCollection()->getName(),
				$sourceField,
			));
		}

		if (isset($suppressedHashes[$sourceHash])) {
			if ($source->hasOriginalValue($sourceField) && $source->getOriginalValue($sourceField) !== null) {
				return;
			}

			throw new StateException(sprintf(
				"Cannot plan write to '%s.%s': suppressed record '%s' in collection '%s' is missing required key field '%s'.",
				$targetCollection->getName(),
				$targetField,
				$sourceHash,
				$source->getCollection()->getName(),
				$sourceField,
			));
		}

		if ($ref->isResolved()) {
			return;
		}

		$sourceWrite = $activeWritesByHash[$sourceHash] ?? null;
		if ($sourceWrite !== null) {
			if (array_key_exists($sourceField, $sourceWrite->values)) {
				return;
			}

			$fieldDef = $sourceWrite->collection->getField($sourceField);
			$generatedWhen = match ($sourceWrite->operation) {
				RowEffectOperation::Insert => When::INSERT,
				RowEffectOperation::Update => When::UPDATE,
				RowEffectOperation::Delete => 0,
			};
			if ($generatedWhen !== 0 && $fieldDef !== null && $fieldDef->isGeneratedWhen($generatedWhen)) {
				return;
			}
		}

		throw new StateException(sprintf(
			"Cannot plan write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
			$targetCollection->getName(),
			$targetField,
			$sourceHash,
			$source->getCollection()->getName(),
			$sourceField,
		));
	}
}
