<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use BackedEnum;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\RelationChange;
use UnitEnum;

final class FlushCompiler
{
	public function __construct(
		private readonly RecordPersistencePlanner $recordPlanner = new RecordPersistencePlanner(),
		private readonly FlushWriteOrderer $orderer = new FlushWriteOrderer(),
		private readonly FlushPlanValidator $validator = new FlushPlanValidator(),
	) {
	}

	public function compile(ChangeSet $changeSet): FlushPlan
	{
		$collected = [];
		$orderIndex = 0;
		$keylessRemovals = [];
		$noOpCleanRecords = [];

		foreach ($changeSet->getRecords() as $record) {
			if ($record->isRemoved() && ! $record->hasKey()) {
				$keylessRemovals[] = $record->getStateHash();

				continue;
			}

			if ($record->isDirty() && $record->getDirtyValues() === []) {
				$noOpCleanRecords[] = $record->getStateHash();

				continue;
			}

			$origin = $this->recordOrigin($record);
			foreach ($this->recordPlanner->plan($record) as $effect) {
				$collected[] = new CollectedEffect($effect, $origin, $orderIndex++, fromRecordNewInsert: $record->isNew());
			}
		}

		foreach ($changeSet->getRelationChanges() as $relationChange) {
			$relation = RelationPersistencePlanner::resolveRelation($relationChange);
			$planner = RelationPersistencePlanner::resolvePlanner($relation);
			$origin = $this->relationOrigin($relationChange);

			foreach ($planner->plan($relation, $relationChange) as $effect) {
				if ($effect->getTarget()->isRecord()) {
					$targetRecord = $effect->getTarget()->getRecord();
					if ($targetRecord !== null && $changeSet->getRecord($targetRecord->getStateHash()) !== $targetRecord) {
						throw new RelationPersistenceException(sprintf(
							"Relation '%s' target RecordState is not managed by the session.",
							$relation->getName(),
						));
					}
				}

				$collected[] = new CollectedEffect($effect, $origin, $orderIndex++);
			}
		}

		if ($collected === []) {
			$plan = new FlushPlan($changeSet, [], $keylessRemovals, $noOpCleanRecords);
			$this->validator->validate($plan);

			return $plan;
		}

		[$plannedValuesByHash, $activeRecordEffectsByHash] = $this->buildPlannedStateMaps($changeSet, $collected);

		[$buckets, $uniqueIdentityByBucket] = $this->bucketEffects(
			$collected,
			$plannedValuesByHash,
			$activeRecordEffectsByHash,
		);

		/** @var array<string, PlannedWrite> $plannedNodes */
		$plannedNodes = [];
		/** @var array<string, int> $nodeOrder */
		$nodeOrder = [];
		/** @var array<string, list<RowEffect>> $nodeEffects */
		$nodeEffects = [];
		/** @var array<string, list<array{field: string, value: mixed}>> $nodeRawAgreements */
		$nodeRawAgreements = [];
		/** @var array<string, true> $activeDeletesByHash */
		$activeDeletesByHash = [];

		foreach ($keylessRemovals as $hash) {
			$activeDeletesByHash[$hash] = true;
		}

		foreach ($buckets as $bucketKey => $items) {
			$snapshot = str_starts_with($bucketKey, 'r:') ? $changeSet->getRecord(substr($bucketKey, 2)) : null;
			$collection = $items[0]->effect->getCollection();
			$uniqueIdentity = $uniqueIdentityByBucket[$bucketKey] ?? [];

			$compiled = $this->mergeBucket(
				$bucketKey,
				$collection,
				$snapshot,
				$uniqueIdentity,
				$items,
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);

			if ($compiled === null) {
				if ($snapshot !== null && $snapshot->isDirty()) {
					$noOpCleanRecords[] = $snapshot->getStateHash();
				}

				continue;
			}

			[$write, $rawAgreements, $minOrder] = $compiled;
			$plannedNodes[$bucketKey] = $write;
			$nodeOrder[$bucketKey] = $minOrder;
			$nodeRawAgreements[$bucketKey] = $rawAgreements;
			$nodeEffects[$bucketKey] = array_map(static fn (CollectedEffect $entry): RowEffect => $entry->effect, $items);

			if ($write->operation === RowEffectOperation::Delete && $write->record !== null) {
				$activeDeletesByHash[$write->record->getStateHash()] = true;
			}
		}

		foreach ($plannedNodes as $bucketKey => $node) {
			$deferred = $this->resolveValueAgreements(
				$node,
				$nodeRawAgreements[$bucketKey],
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
				$activeDeletesByHash,
			);
			if ($deferred !== $node->deferredValueAgreements) {
				$plannedNodes[$bucketKey] = new PlannedWrite(
					$node->operation,
					$node->collection,
					$node->record,
					$node->uniqueIdentity,
					$node->values,
					$node->conditions,
					$node->expectedAffectedRows,
					$deferred,
					$node->origins,
					$node->fieldOrigins,
				);
			}
		}

		$resolveTargetKey = function (RowTarget $target) use ($plannedValuesByHash, $activeRecordEffectsByHash): string {
			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);

				return 'r:' . $record->getStateHash();
			}

			return $this->canonicalUniqueSignature(
				$target->getCollection(),
				$target->getFields(),
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);
		};

		$sortedKeys = $this->orderer->order($plannedNodes, $nodeEffects, $nodeOrder, $resolveTargetKey);

		$writes = [];
		foreach ($sortedKeys as $key) {
			$writes[] = $plannedNodes[$key];
		}

		$plan = new FlushPlan($changeSet, $writes, $keylessRemovals, array_values(array_unique($noOpCleanRecords)));
		$this->validator->validate($plan);

		return $plan;
	}

	/**
	 * @param list<CollectedEffect> $collected
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<CollectedEffect>>}
	 */
	private function buildPlannedStateMaps(ChangeSet $changeSet, array $collected): array
	{
		$plannedValuesByHash = [];
		foreach ($changeSet->getAllRecords() as $snapshot) {
			$plannedValuesByHash[$snapshot->getStateHash()] = $snapshot->getValues();
		}

		/** @var array<string, list<CollectedEffect>> $activeRecordEffectsByHash */
		$activeRecordEffectsByHash = [];
		foreach ($collected as $item) {
			$target = $item->effect->getTarget();
			if (! $target->isRecord()) {
				continue;
			}

			$record = $target->getRecord();
			if ($record === null) {
				continue;
			}

			$hash = $record->getStateHash();
			$activeRecordEffectsByHash[$hash][] = $item;
			$op = $item->effect->getOperation();
			if ($op === RowEffectOperation::Insert || $op === RowEffectOperation::Update) {
				foreach ($item->effect->getValues() as $field => $value) {
					$existing = $plannedValuesByHash[$hash][$field] ?? null;
					if (! array_key_exists($field, $plannedValuesByHash[$hash]) || ($existing === null && $value !== null) || ! $item->fromRecordNewInsert) {
						$plannedValuesByHash[$hash][$field] = $value;
					}
				}
			}
		}

		return [$plannedValuesByHash, $activeRecordEffectsByHash];
	}

	/**
	 * @param list<CollectedEffect> $collected
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array{
	 *   0: array<string, list<CollectedEffect>>,
	 *   1: array<string, array<string, mixed>>,
	 * }
	 */
	private function bucketEffects(
		array $collected,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): array {
		/** @var array<string, list<CollectedEffect>> $buckets */
		$buckets = [];
		/** @var array<string, array<string, mixed>> $uniqueIdentityByBucket */
		$uniqueIdentityByBucket = [];

		foreach ($collected as $item) {
			$target = $item->effect->getTarget();

			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);
				$buckets['r:' . $record->getStateHash()][] = $item;

				continue;
			}

			$fields = $target->getFields();
			$signature = $this->canonicalUniqueSignature(
				$target->getCollection(),
				$fields,
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);
			$uniqueIdentityByBucket[$signature] ??= $fields;
			$buckets[$signature][] = $item;
		}

		return [$buckets, $uniqueIdentityByBucket];
	}

	/**
	 * @param list<CollectedEffect> $items
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array{0: PlannedWrite, 1: list<array{field: string, value: mixed}>, 2: int}|null
	 */
	private function mergeBucket(
		string $bucketKey,
		CollectionInterface $collection,
		?RecordSnapshot $snapshot,
		array $uniqueIdentity,
		array $items,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): ?array {
		$inserts = [];
		$updates = [];
		$deletes = [];

		foreach ($items as $item) {
			match ($item->effect->getOperation()) {
				RowEffectOperation::Insert => $inserts[] = $item,
				RowEffectOperation::Update => $updates[] = $item,
				RowEffectOperation::Delete => $deletes[] = $item,
			};
		}

		$rowLabel = $snapshot !== null
			? ($snapshot->getKey()?->getDebugString() ?? $snapshot->getStateHash())
			: $bucketKey;

		if ($inserts !== [] && $deletes !== []) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s' row '%s': insert from %s conflicts with delete from %s.",
				$collection->getName(),
				$rowLabel,
				$inserts[0]->origin,
				$deletes[0]->origin,
			));
		}

		if ($inserts !== [] && $updates !== [] && ($snapshot === null || ! $snapshot->isNew())) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s' row '%s': insert from %s conflicts with update from %s.",
				$collection->getName(),
				$rowLabel,
				$inserts[0]->origin,
				$updates[0]->origin,
			));
		}

		if ($deletes !== [] && $updates !== []) {
			foreach ($updates as $updateItem) {
				$this->assertNoOpAgainstDeletion(
					$collection,
					$snapshot,
					$updateItem->effect,
					$deletes[0]->origin,
					$updateItem->origin,
					$plannedValuesByHash,
					$activeRecordEffectsByHash,
				);
			}
		} elseif ($snapshot !== null && $snapshot->isRemoved() && $updates !== []) {
			foreach ($updates as $updateItem) {
				$this->assertNoOpAgainstDeletion(
					$collection,
					$snapshot,
					$updateItem->effect,
					$this->recordOrigin($snapshot),
					$updateItem->origin,
					$plannedValuesByHash,
					$activeRecordEffectsByHash,
				);
			}

			return null;
		}

		$operation = match (true) {
			$deletes !== [] => RowEffectOperation::Delete,
			$inserts !== [] => RowEffectOperation::Insert,
			default => RowEffectOperation::Update,
		};

		$expected = $items[0]->effect->getExpectedAffectedRows();
		$origins = [$items[0]->origin];
		$minOrder = $items[0]->order;

		foreach (array_slice($items, 1) as $item) {
			$origins[] = $item->origin;
			$minOrder = min($minOrder, $item->order);
			$mergedExpected = $expected->intersect($item->effect->getExpectedAffectedRows());
			if ($mergedExpected === null) {
				throw new StateException(sprintf(
					"Conflicting expected affected-row counts on collection '%s' row '%s' between %s (%s) and %s (%s).",
					$collection->getName(),
					$rowLabel,
					$items[0]->origin,
					$expected->describe(),
					$item->origin,
					$item->effect->getExpectedAffectedRows()->describe(),
				));
			}
			$expected = $mergedExpected;
		}

		if ($expected->accepts(0) && count($items) > 1) {
			$first = $items[0];
			$firstConditions = $first->effect->getConditions();
			foreach (array_slice($items, 1) as $other) {
				if ($firstConditions !== $other->effect->getConditions()) {
					throw new StateException(sprintf(
						"Conflicting conditional writes on collection '%s' row '%s': cannot merge independently guarded optional effects from %s and %s.",
						$collection->getName(),
						$rowLabel,
						$first->origin,
						$other->origin,
					));
				}
			}
		}

		$conditions = [];
		$rawAgreements = [];

		foreach ($items as $item) {
			$effect = $item->effect;
			$fieldSource = $effect->getFieldSource();

			foreach ($effect->getConditions() as $condition) {
				$conditions[] = [
					'condition' => $condition,
					'fieldSource' => $fieldSource,
				];
			}

			foreach ($effect->getValueAgreements() as $agreement) {
				$rawAgreements[] = $agreement;
			}
		}

		$mergedValues = [];
		$fieldOrigins = [];

		if ($operation !== RowEffectOperation::Delete) {
			[$mergedValues, $fieldOrigins] = $this->mergeValues(
				$collection,
				$rowLabel,
				$items,
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);
		}

		if ($operation === RowEffectOperation::Update) {
			if ($snapshot !== null && ! $snapshot->hasKey()) {
				throw new InvalidCommandException(sprintf(
					"Dirty record for collection '%s' cannot be planned without a key.",
					$collection->getName(),
				));
			}

			$baselineValues = $snapshot !== null
				? ($snapshot->getOriginalValues() + ($snapshot->getKey()?->getValues() ?? []))
				: $uniqueIdentity;
			$mergedValues = $this->stripNoOpUpdates(
				$baselineValues,
				$mergedValues,
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);

			if ($mergedValues === []) {
				return null;
			}
		}

		if ($operation === RowEffectOperation::Delete && $snapshot !== null && ! $snapshot->hasKey()) {
			return null;
		}

		return [
			new PlannedWrite(
				$operation,
				$collection,
				$snapshot,
				$uniqueIdentity,
				$mergedValues,
				$conditions,
				$expected,
				[],
				array_values(array_unique($origins)),
				$fieldOrigins,
			),
			$rawAgreements,
			$minOrder,
		];
	}

	/**
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 */
	private function assertNoOpAgainstDeletion(
		CollectionInterface $collection,
		?RecordSnapshot $snapshot,
		RowEffect $updateEffect,
		string $deleteOrigin,
		string $updateOrigin,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): void {
		if ($snapshot === null) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s': delete from %s conflicts with update from %s.",
				$collection->getName(),
				$deleteOrigin,
				$updateOrigin,
			));
		}

		foreach ($updateEffect->getValues() as $field => $value) {
			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if ($known && $snapshot->hasOriginalValue($field) && $snapshot->getOriginalValue($field) === $concrete) {
				continue;
			}

			throw new StateException(sprintf(
				"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it (%s vs %s).",
				$snapshot->getStateHash(),
				$collection->getName(),
				$deleteOrigin,
				$updateOrigin,
			));
		}
	}

	/**
	 * @param list<CollectedEffect> $items
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function mergeValues(
		CollectionInterface $collection,
		string $rowLabel,
		array $items,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): array {
		$merged = [];
		$fieldOrigins = [];
		$placeholders = [];

		foreach ($items as $item) {
			$effect = $item->effect;
			if ($effect->getOperation() === RowEffectOperation::Delete) {
				continue;
			}

			foreach ($effect->getValues() as $field => $value) {
				if (! array_key_exists($field, $merged)) {
					$merged[$field] = $value;
					$fieldOrigins[$field] = $item->origin;
					$placeholders[$field] = $item->fromRecordNewInsert && $value === null;

					continue;
				}

				if ($placeholders[$field] === true) {
					$merged[$field] = $value;
					if ($value !== null) {
						$fieldOrigins[$field] = $item->origin;
						$placeholders[$field] = false;
					}

					continue;
				}

				if ($item->fromRecordNewInsert && $value === null) {
					continue;
				}

				$existing = $merged[$field];
				if ($existing instanceof ValueRef && $value instanceof ValueRef && $existing->equals($value)) {
					continue;
				}

				[$knownExisting, $concreteExisting] = $this->resolveKnownValue($existing, $plannedValuesByHash, $activeRecordEffectsByHash);
				[$knownNext, $concreteNext] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);

				if ($knownExisting && $knownNext && $concreteExisting === $concreteNext) {
					continue;
				}

				throw new StateException(sprintf(
					"Conflicting writes to '%s.%s' on row '%s' between %s and %s.",
					$collection->getName(),
					$field,
					$rowLabel,
					$fieldOrigins[$field],
					$item->origin,
				));
			}
		}

		return [$merged, $fieldOrigins];
	}

	/**
	 * @param array<string, mixed> $baselineValues
	 * @param array<string, mixed> $mergedValues
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array<string, mixed>
	 */
	private function stripNoOpUpdates(
		array $baselineValues,
		array $mergedValues,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): array {
		foreach ($mergedValues as $field => $value) {
			if ($value instanceof ValueRef) {
				$srcRecord = $value->getRecord();
				if ($srcRecord->isNew()) {
					continue;
				}

				$srcHash = $srcRecord->getStateHash();
				$srcField = $value->getField();
				$srcFieldMutated = false;

				foreach ($activeRecordEffectsByHash[$srcHash] ?? [] as $entry) {
					if (array_key_exists($srcField, $entry->effect->getValues())) {
						$srcFieldMutated = true;

						break;
					}

					if ($entry->effect->getOperation() === RowEffectOperation::Update) {
						$fieldDef = $srcRecord->getCollection()->getField($srcField);
						if ($fieldDef !== null && $fieldDef->isGeneratedWhen(When::UPDATE)) {
							$srcFieldMutated = true;

							break;
						}
					}
				}

				if ($srcFieldMutated) {
					continue;
				}
			}

			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if (! $known || ! array_key_exists($field, $baselineValues)) {
				continue;
			}

			[$knownBaseline, $concreteBaseline] = $this->resolveKnownValue($baselineValues[$field], $plannedValuesByHash, $activeRecordEffectsByHash);
			if ($knownBaseline && $concreteBaseline === $concrete) {
				unset($mergedValues[$field]);
			}
		}

		return $mergedValues;
	}

	/**
	 * @param list<array{field: string, value: mixed}> $rawAgreements
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @param array<string, true> $activeDeletesByHash
	 * @return list<array{field: string, value: mixed}>
	 */
	private function resolveValueAgreements(
		PlannedWrite $write,
		array $rawAgreements,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		array $activeDeletesByHash,
	): array {
		$deferred = [];

		foreach ($rawAgreements as $agreement) {
			$field = $agreement['field'];
			$agreedValue = $agreement['value'];

			if (
				$agreedValue instanceof ValueRef
				&& ($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update)
				&& ($agreedValue->getRecord()->isRemoved() || isset($activeDeletesByHash[$agreedValue->getRecord()->getStateHash()]))
			) {
				$deferred[] = $agreement;

				continue;
			}

			$primaryValue = match (true) {
				array_key_exists($field, $write->values) => $write->values[$field],
				array_key_exists($field, $write->uniqueIdentity) => $write->uniqueIdentity[$field],
				$write->record !== null && $write->record->hasValue($field) => $write->record->getValue($field),
				default => null,
			};

			[$knownPrimary, $concretePrimary] = $this->resolveKnownValue($primaryValue, $plannedValuesByHash, $activeRecordEffectsByHash);
			[$knownAgreed, $concreteAgreed] = $this->resolveKnownValue($agreedValue, $plannedValuesByHash, $activeRecordEffectsByHash);

			if ($knownPrimary && $knownAgreed) {
				if ($concretePrimary !== $concreteAgreed) {
					throw new RelationPersistenceException(sprintf(
						"Conflicting values for shared field '%s.%s': endpoint values do not match.",
						$write->collection->getName(),
						$field,
					));
				}

				continue;
			}

			$deferred[] = $agreement;
		}

		return $deferred;
	}

	/**
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @param array<string, true> $visiting
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolveKnownValue(
		mixed $value,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		array $visiting = [],
	): array {
		if (! $value instanceof ValueRef) {
			return [true, $value];
		}

		$source = $value->getRecord();
		$hash = $source->getStateHash();
		$field = $value->getField();
		$visitKey = $hash . "\0" . $field;
		if (isset($visiting[$visitKey])) {
			return [false, $value];
		}
		$visiting[$visitKey] = true;

		if (isset($activeRecordEffectsByHash[$hash])) {
			foreach ($activeRecordEffectsByHash[$hash] as $entry) {
				if ($entry->effect->getOperation() === RowEffectOperation::Update) {
					$fieldDef = $source->getCollection()->getField($field);
					if ($fieldDef !== null && $fieldDef->isGeneratedWhen(When::UPDATE)) {
						return [false, $value];
					}
				}
			}
		}

		$sourceValues = $plannedValuesByHash[$hash] ?? $source->getValues();
		if (! array_key_exists($field, $sourceValues) || $sourceValues[$field] === null) {
			return [false, $value];
		}

		$candidate = $sourceValues[$field];
		if ($candidate instanceof ValueRef) {
			return $this->resolveKnownValue($candidate, $plannedValuesByHash, $activeRecordEffectsByHash, $visiting);
		}

		return [true, $candidate];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 */
	private function canonicalUniqueSignature(
		CollectionInterface $collection,
		array $fields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): string {
		ksort($fields);
		$tokens = [];

		foreach ($fields as $field => $value) {
			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if ($known) {
				$tokens[$field] = ['c', $this->canonicalValueToken($concrete)];
			} elseif ($value instanceof ValueRef) {
				$tokens[$field] = ['r', $value->getRecord()->getStateHash() . "\0" . $value->getField()];
			} else {
				$tokens[$field] = ['c', $this->canonicalValueToken($value)];
			}
		}

		return 'u:' . $collection->getName() . ':' . json_encode($tokens, JSON_THROW_ON_ERROR);
	}

	private function canonicalValueToken(mixed $value): mixed
	{
		return match (true) {
			$value === null => ['null'],
			is_bool($value) => ['bool', $value],
			is_int($value) => ['int', $value],
			is_float($value) => ['float', $value],
			is_string($value) => ['string', base64_encode($value)],
			$value instanceof BackedEnum => ['enum', $value::class, $value->value],
			$value instanceof UnitEnum => ['unit_enum', $value::class, $value->name],
			is_array($value) => ['array', array_map($this->canonicalValueToken(...), $value)],
			is_object($value) => ['object', spl_object_id($value)],
			default => ['other', get_debug_type($value)],
		};
	}

	private function recordOrigin(RecordSnapshot $record): string
	{
		return sprintf(
			"record '%s' (%s)",
			$record->getCollection()->getName(),
			$record->getKey()?->getDebugString() ?? $record->getStateHash(),
		);
	}

	private function relationOrigin(RelationChange $change): string
	{
		$owner = $change->getOwner();

		return sprintf(
			"relation '%s.%s' (%s)",
			$owner->getCollection()->getName(),
			$change->getRelationName(),
			$owner->getKey()?->getDebugString() ?? $owner->getStateHash(),
		);
	}
}
