<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\PlannedWrite;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\ValueRef;

final class ResolvableKeyReferenceRule implements FlushPlanRuleInterface
{
	public function validate(FlushPlan $plan): void
	{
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
						$this->assertValueRefValid($write->collection, (string) $field, $value, $activeWritesByHash);
					}
				}
			}

			foreach ($write->deferredValueAgreements as $agreement) {
				if ($agreement['value'] instanceof ValueRef) {
					$this->assertValueRefValid($write->collection, $agreement['field'], $agreement['value'], $activeWritesByHash);
				}
			}
		}
	}

	/**
	 * @param array<string, PlannedWrite> $activeWritesByHash
	 */
	private function assertValueRefValid(
		CollectionInterface $targetCollection,
		string $targetField,
		ValueRef $ref,
		array $activeWritesByHash,
	): void {
		$source = $ref->getRecord();
		$sourceHash = $source->getStateHash();
		$sourceField = $ref->getField();

		if ($source->isNew() || $ref->isResolved()) {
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
