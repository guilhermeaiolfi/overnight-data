<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\Query\Condition\ConditionInterface;
use function ON\Data\Query\x;
use UnitEnum;

final class FlushCompiler
{
	public function __construct(
		private readonly RecordPersistencePlanner $recordPlanner = new RecordPersistencePlanner(),
		private readonly FlushWriteOrderer $orderer = new FlushWriteOrderer(),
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
			return new FlushPlan($changeSet, [], $keylessRemovals, $noOpCleanRecords);
		}

		[$plannedValuesByHash, $activeRecordEffectsByHash] = $this->buildPlannedStateMaps($changeSet, $collected);
		$equivalence = $this->buildValueRefEquivalence($collected, $plannedValuesByHash, $activeRecordEffectsByHash);

		[$buckets, $uniqueKeyMap, $uniqueIdentityByBucket] = $this->bucketEffects(
			$collected,
			$changeSet,
			$plannedValuesByHash,
			$activeRecordEffectsByHash,
			$equivalence,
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
				$equivalence,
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

		$activeWritesByHash = [];
		foreach ($plannedNodes as $node) {
			if ($node->record !== null) {
				$activeWritesByHash[$node->record->getStateHash()] = $node;
			}
		}

		foreach ($plannedNodes as $bucketKey => $node) {
			$this->validateValueReferences(
				$node,
				$activeDeletesByHash,
				$activeWritesByHash,
			);
			$deferred = $this->resolveValueAgreements(
				$node,
				$nodeRawAgreements[$bucketKey],
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
				$activeDeletesByHash,
				$activeWritesByHash,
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
					$node->evictOnZeroRows,
				);
			}
		}

		$resolveTargetKey = function (RowTarget $target) use ($uniqueKeyMap, $plannedValuesByHash, $activeRecordEffectsByHash, $equivalence): string {
			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);

				return 'r:' . $record->getStateHash();
			}

			$signature = $this->canonicalUniqueSignature(
				$target->getCollection(),
				$target->getFields(),
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
				$equivalence,
			);

			return $uniqueKeyMap[$signature] ?? $signature;
		};

		$sortedKeys = $this->orderer->order($plannedNodes, $nodeEffects, $nodeOrder, $resolveTargetKey);

		$writes = [];
		foreach ($sortedKeys as $key) {
			$writes[] = $plannedNodes[$key];
		}

		return new FlushPlan($changeSet, $writes, $keylessRemovals, array_values(array_unique($noOpCleanRecords)));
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
	 */
	private function buildValueRefEquivalence(
		array $collected,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): ValueRefEquivalence {
		$equivalence = new ValueRefEquivalence();

		foreach ($collected as $item) {
			$effect = $item->effect;
			$values = $effect->getValues();
			$target = $effect->getTarget();

			foreach ($effect->getValueAgreements() as $agreement) {
				$field = $agreement['field'];
				$agreed = $agreement['value'];

				$primary = match (true) {
					array_key_exists($field, $values) => $values[$field],
					$target->isUnique() && array_key_exists($field, $target->getFields()) => $target->getFields()[$field],
					$target->isRecord() && $target->getRecord() !== null => $plannedValuesByHash[$target->getRecord()->getStateHash()][$field] ?? null,
					default => null,
				};

				[$knownPrimary, $concretePrimary] = $this->resolveKnownValue($primary, $plannedValuesByHash, $activeRecordEffectsByHash);
				[$knownAgreed, $concreteAgreed] = $this->resolveKnownValue($agreed, $plannedValuesByHash, $activeRecordEffectsByHash);

				if (! $knownPrimary && $primary instanceof ValueRef && ! $knownAgreed && $agreed instanceof ValueRef) {
					$equivalence->unionRefs($primary, $agreed);
				} elseif (! $knownPrimary && $primary instanceof ValueRef && $knownAgreed) {
					$equivalence->bindConcrete($primary, $concreteAgreed);
				} elseif ($knownPrimary && ! $knownAgreed && $agreed instanceof ValueRef) {
					$equivalence->bindConcrete($agreed, $concretePrimary);
				}
			}
		}

		return $equivalence;
	}

	/**
	 * @param list<CollectedEffect> $collected
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array{
	 *   0: array<string, list<CollectedEffect>>,
	 *   1: array<string, string>,
	 *   2: array<string, array<string, mixed>>,
	 * }
	 */
	private function bucketEffects(
		array $collected,
		ChangeSet $changeSet,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		ValueRefEquivalence $equivalence,
	): array {
		/** @var array<string, list<CollectedEffect>> $buckets */
		$buckets = [];
		/** @var array<string, string> $uniqueKeyMap */
		$uniqueKeyMap = [];
		/** @var array<string, array<string, mixed>> $uniqueIdentityByBucket */
		$uniqueIdentityByBucket = [];

		foreach ($collected as $item) {
			$effect = $item->effect;
			$target = $effect->getTarget();

			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);
				$buckets['r:' . $record->getStateHash()][] = $item;

				continue;
			}

			$collection = $target->getCollection();
			$fields = $target->getFields();
			$matches = $this->findMatchingTrackedRecords($collection, $fields, $changeSet, $plannedValuesByHash, $activeRecordEffectsByHash, $equivalence);

			if (count($matches) > 1) {
				throw new StateException(sprintf(
					"Ambiguous unique row target for collection '%s' (%s): multiple tracked records match.",
					$collection->getName(),
					$item->origin,
				));
			}

			$signature = $this->canonicalUniqueSignature($collection, $fields, $plannedValuesByHash, $activeRecordEffectsByHash, $equivalence);

			if (count($matches) === 1) {
				$match = $matches[0]['record'];
				$matchedOnOriginal = $matches[0]['matchedOnOriginal'];
				$matchHash = $match->getStateHash();
				$op = $effect->getOperation();

				if ($op === RowEffectOperation::Delete) {
					$bucketKey = 'r:' . $matchHash;
					$guardFields = $this->computeTupleGuardFields($match, $fields, $matchedOnOriginal, $plannedValuesByHash, $activeRecordEffectsByHash);
					$buckets[$bucketKey][] = $item->withBinding($effect, evictOnZeroRows: true, tupleGuardFields: $guardFields);
					$uniqueKeyMap[$signature] = $bucketKey;

					continue;
				}

				if ($op === RowEffectOperation::Insert) {
					if ($match->isNew() || ! $match->isClean() || isset($activeRecordEffectsByHash[$matchHash])) {
						$bucketKey = 'r:' . $matchHash;
						$buckets[$bucketKey][] = $item;
						$uniqueKeyMap[$signature] = $bucketKey;

						continue;
					}
				} else {
					$bucketKey = 'r:' . $matchHash;
					$guardFields = $this->computeTupleGuardFields($match, $fields, $matchedOnOriginal, $plannedValuesByHash, $activeRecordEffectsByHash);
					$buckets[$bucketKey][] = $item->withBinding($effect, evictOnZeroRows: false, tupleGuardFields: $guardFields);
					$uniqueKeyMap[$signature] = $bucketKey;

					continue;
				}
			} else {
				$this->assertNoBlindPrimaryKeyAmbiguity(
					$collection,
					$fields,
					$effect,
					$item->origin,
					$changeSet,
					$plannedValuesByHash,
					$activeRecordEffectsByHash,
				);
			}

			$uniqueKeyMap[$signature] = $signature;
			$uniqueIdentityByBucket[$signature] ??= $fields;
			$buckets[$signature][] = $item;
		}

		return [$buckets, $uniqueKeyMap, $uniqueIdentityByBucket];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return list<array{record: RecordSnapshot, matchedOnOriginal: bool}>
	 */
	private function findMatchingTrackedRecords(
		CollectionInterface $collection,
		array $fields,
		ChangeSet $changeSet,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		ValueRefEquivalence $equivalence,
	): array {
		$matches = [];
		$collectionName = $collection->getName();

		foreach ($changeSet->getAllRecords() as $tracked) {
			if ($tracked->getCollection()->getName() !== $collectionName) {
				continue;
			}

			$hash = $tracked->getStateHash();
			$planned = $plannedValuesByHash[$hash] ?? $tracked->getValues();

			if ($tracked->isNew()) {
				if ($this->fieldsMatchValueMap($fields, $planned, $plannedValuesByHash, $activeRecordEffectsByHash, $equivalence, allowSymbolicRefs: true)) {
					$matches[] = ['record' => $tracked, 'matchedOnOriginal' => false];
				}

				continue;
			}

			$original = $tracked->getOriginalValues();
			if ($this->fieldsMatchValueMap($fields, $original, $plannedValuesByHash, $activeRecordEffectsByHash, $equivalence, allowSymbolicRefs: false)) {
				$matches[] = ['record' => $tracked, 'matchedOnOriginal' => true];

				continue;
			}

			if (($tracked->isDirty() || isset($activeRecordEffectsByHash[$hash])) && ! $tracked->isRemoved()) {
				if ($this->fieldsMatchValueMap($fields, $planned, $plannedValuesByHash, $activeRecordEffectsByHash, $equivalence, allowSymbolicRefs: true)) {
					$matches[] = ['record' => $tracked, 'matchedOnOriginal' => false];
				}
			}
		}

		return $matches;
	}

	/**
	 * @param array<string, mixed> $targetFields
	 * @param array<string, mixed> $recordFields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 */
	private function fieldsMatchValueMap(
		array $targetFields,
		array $recordFields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		ValueRefEquivalence $equivalence,
		bool $allowSymbolicRefs,
	): bool {
		foreach ($targetFields as $field => $targetValue) {
			if (! array_key_exists($field, $recordFields)) {
				return false;
			}

			$recordValue = $recordFields[$field];
			if (
				$allowSymbolicRefs
				&& $recordValue instanceof ValueRef
				&& $targetValue instanceof ValueRef
				&& ($recordValue->equals($targetValue) || $equivalence->areEquivalent($recordValue, $targetValue))
			) {
				continue;
			}

			[$knownRecord, $concreteRecord] = $this->resolveKnownValue($recordValue, $plannedValuesByHash, $activeRecordEffectsByHash);
			[$knownTarget, $concreteTarget] = $this->resolveKnownValue($targetValue, $plannedValuesByHash, $activeRecordEffectsByHash);

			if (! $knownRecord && $recordValue instanceof ValueRef) {
				[$knownRecord, $concreteRecord] = $equivalence->getConcreteBinding($recordValue);
			}
			if (! $knownTarget && $targetValue instanceof ValueRef) {
				[$knownTarget, $concreteTarget] = $equivalence->getConcreteBinding($targetValue);
			}

			if (! $knownRecord || ! $knownTarget || ! ValueEquality::equals($concreteRecord, $concreteTarget)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array<string, mixed>
	 */
	private function computeTupleGuardFields(
		RecordSnapshot $match,
		array $fields,
		bool $matchedOnOriginal,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): array {
		$key = $match->getKey();
		if ($key === null) {
			return [];
		}

		$pkValues = $key->getValues();
		$guardFields = [];

		foreach ($fields as $field => $targetValue) {
			if (array_key_exists($field, $pkValues)) {
				continue;
			}

			if ($matchedOnOriginal && $match->hasOriginalValue($field)) {
				$guardFields[$field] = $match->getOriginalValue($field);
			} else {
				[$known, $concrete] = $this->resolveKnownValue($targetValue, $plannedValuesByHash, $activeRecordEffectsByHash);
				if ($known) {
					$guardFields[$field] = $concrete;
				}
			}
		}

		ksort($guardFields);

		return $guardFields;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 */
	private function assertNoBlindPrimaryKeyAmbiguity(
		CollectionInterface $collection,
		array $fields,
		RowEffect $effect,
		string $origin,
		ChangeSet $changeSet,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): void {
		if (
			$effect->getOperation() === RowEffectOperation::Insert
			&& $this->hasUnresolvedValueRefToNewRecord($fields, $plannedValuesByHash, $activeRecordEffectsByHash)
		) {
			return;
		}

		$collectionName = $collection->getName();
		$requiredFields = array_keys($fields);

		foreach ($changeSet->getAllRecords() as $tracked) {
			if ($tracked->getCollection()->getName() !== $collectionName || $tracked->isNew()) {
				continue;
			}

			$hash = $tracked->getStateHash();
			if (! isset($activeRecordEffectsByHash[$hash])) {
				continue;
			}

			$missing = array_diff($requiredFields, array_keys($tracked->getOriginalValues()));
			if ($missing === []) {
				continue;
			}

			$otherOrigin = $activeRecordEffectsByHash[$hash][0]->origin;

			throw new StateException(sprintf(
				"Ambiguous cross-address write on collection '%s': %s cannot be reconciled with PK-only write from %s because join fields (%s) were not loaded.",
				$collectionName,
				$origin,
				$otherOrigin,
				implode(', ', $missing),
			));
		}
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 */
	private function hasUnresolvedValueRefToNewRecord(
		array $fields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): bool {
		foreach ($fields as $value) {
			if (! $value instanceof ValueRef || ! $value->getRecord()->isNew()) {
				continue;
			}

			[$known] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if (! $known) {
				return true;
			}
		}

		return false;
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
		ValueRefEquivalence $equivalence,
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
		$evictOnZeroRows = $items[0]->evictOnZeroRows;

		foreach (array_slice($items, 1) as $item) {
			$origins[] = $item->origin;
			$minOrder = min($minOrder, $item->order);
			$evictOnZeroRows = $evictOnZeroRows || $item->evictOnZeroRows;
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
			foreach (array_slice($items, 1) as $other) {
				if (! $this->guardsAreIdentical(
					$first->effect->getConditions(),
					$first->tupleGuardFields,
					$other->effect->getConditions(),
					$other->tupleGuardFields,
				)) {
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
		/** @var array<string, list<mixed>> $emittedTupleGuards */
		$emittedTupleGuards = [];

		foreach ($items as $item) {
			$effect = $item->effect;
			$fieldSource = $effect->getFieldSource();

			foreach ($effect->getConditions() as $condition) {
				$conditions[] = [
					'condition' => $condition,
					'fieldSource' => $fieldSource,
				];
			}

			foreach ($item->tupleGuardFields as $field => $guardValue) {
				$alreadyEmitted = false;
				foreach ($emittedTupleGuards[$field] ?? [] as $existingGuardValue) {
					if (ValueEquality::equals($existingGuardValue, $guardValue)) {
						$alreadyEmitted = true;

						break;
					}
				}
				if ($alreadyEmitted) {
					continue;
				}
				$emittedTupleGuards[$field][] = $guardValue;
				$fieldRef = $effect->field($field);
				$conditions[] = [
					'condition' => $guardValue === null ? x()->isNull($fieldRef) : $fieldRef->eq($guardValue),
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
				$equivalence,
			);
		}

		if ($operation === RowEffectOperation::Update) {
			if ($snapshot !== null && ! $snapshot->hasKey()) {
				throw new InvalidCommandException(sprintf(
					"Dirty record for collection '%s' cannot be planned without a key.",
					$collection->getName(),
				));
			}

			$mergedValues = $this->assertNoPrimaryKeyMutation(
				$collection,
				$snapshot,
				$uniqueIdentity,
				$mergedValues,
				$fieldOrigins,
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);

			$baselineValues = $snapshot !== null ? $snapshot->getOriginalValues() : $uniqueIdentity;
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
				$evictOnZeroRows,
			),
			$rawAgreements,
			$minOrder,
		];
	}

	/**
	 * @param list<ConditionInterface> $conditionsA
	 * @param array<string, mixed> $tupleGuardsA
	 * @param list<ConditionInterface> $conditionsB
	 * @param array<string, mixed> $tupleGuardsB
	 */
	private function guardsAreIdentical(
		array $conditionsA,
		array $tupleGuardsA,
		array $conditionsB,
		array $tupleGuardsB,
	): bool {
		if ($conditionsA !== $conditionsB || count($tupleGuardsA) !== count($tupleGuardsB)) {
			return false;
		}

		foreach ($tupleGuardsA as $field => $value) {
			if (! array_key_exists($field, $tupleGuardsB) || ! ValueEquality::equals($value, $tupleGuardsB[$field])) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, mixed> $mergedValues
	 * @param array<string, string> $fieldOrigins
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @return array<string, mixed>
	 */
	private function assertNoPrimaryKeyMutation(
		CollectionInterface $collection,
		?RecordSnapshot $snapshot,
		array $uniqueIdentity,
		array $mergedValues,
		array $fieldOrigins,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): array {
		if (! $collection->hasPrimaryKey()) {
			return $mergedValues;
		}

		$pkLookup = $snapshot !== null ? ($snapshot->getKey()?->getValues() ?? []) : $uniqueIdentity;

		foreach ($collection->getPrimaryKey() as $pkField) {
			if (! array_key_exists($pkField, $mergedValues)) {
				continue;
			}

			if (array_key_exists($pkField, $pkLookup)) {
				[$knownExisting, $concreteExisting] = $this->resolveKnownValue($pkLookup[$pkField], $plannedValuesByHash, $activeRecordEffectsByHash);
				[$knownNext, $concreteNext] = $this->resolveKnownValue($mergedValues[$pkField], $plannedValuesByHash, $activeRecordEffectsByHash);

				if ($knownExisting && $knownNext && ValueEquality::equals($concreteExisting, $concreteNext)) {
					unset($mergedValues[$pkField]);

					continue;
				}
			}

			throw new StateException(sprintf(
				"Cannot edit primary key field '%s.%s' on existing record via %s.",
				$collection->getName(),
				$pkField,
				$fieldOrigins[$pkField],
			));
		}

		return $mergedValues;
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
			if ($known && $snapshot->hasOriginalValue($field) && ValueEquality::equals($snapshot->getOriginalValue($field), $concrete)) {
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
		ValueRefEquivalence $equivalence,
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
				if ($existing instanceof ValueRef && $value instanceof ValueRef && ($existing->equals($value) || $equivalence->areEquivalent($existing, $value))) {
					continue;
				}

				[$knownExisting, $concreteExisting] = $this->resolveKnownValue($existing, $plannedValuesByHash, $activeRecordEffectsByHash);
				[$knownNext, $concreteNext] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);

				if ($knownExisting && $knownNext && ValueEquality::equals($concreteExisting, $concreteNext)) {
					continue;
				}

				if (! $knownExisting && $existing instanceof ValueRef && $knownNext) {
					[$bound, $boundValue] = $equivalence->getConcreteBinding($existing);
					if ($bound && ValueEquality::equals($boundValue, $concreteNext)) {
						$merged[$field] = $value;
						$fieldOrigins[$field] = $item->origin;

						continue;
					}
				}

				if ($knownExisting && ! $knownNext && $value instanceof ValueRef) {
					[$bound, $boundValue] = $equivalence->getConcreteBinding($value);
					if ($bound && ValueEquality::equals($boundValue, $concreteExisting)) {
						continue;
					}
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
				$srcHash = $value->getRecord()->getStateHash();
				if (isset($activeRecordEffectsByHash[$srcHash]) || $value->getRecord()->isNew()) {
					continue;
				}
			}

			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if ($known && array_key_exists($field, $baselineValues) && ValueEquality::equals($baselineValues[$field], $concrete)) {
				unset($mergedValues[$field]);
			}
		}

		return $mergedValues;
	}

	/**
	 * @param array<string, true> $activeDeletesByHash
	 * @param array<string, PlannedWrite> $activeWritesByHash
	 */
	private function validateValueReferences(
		PlannedWrite $write,
		array $activeDeletesByHash,
		array $activeWritesByHash,
	): void {
		foreach ([$write->values, $write->uniqueIdentity] as $map) {
			foreach ($map as $field => $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$this->assertValueRefValid(
					$write->collection,
					(string) $field,
					$value,
					$write->operation,
					$activeDeletesByHash,
					$activeWritesByHash,
				);
			}
		}
	}

	/**
	 * @param list<array{field: string, value: mixed}> $rawAgreements
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<CollectedEffect>> $activeRecordEffectsByHash
	 * @param array<string, true> $activeDeletesByHash
	 * @param array<string, PlannedWrite> $activeWritesByHash
	 * @return list<array{field: string, value: mixed}>
	 */
	private function resolveValueAgreements(
		PlannedWrite $write,
		array $rawAgreements,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		array $activeDeletesByHash,
		array $activeWritesByHash,
	): array {
		$deferred = [];

		foreach ($rawAgreements as $agreement) {
			$field = $agreement['field'];
			$agreedValue = $agreement['value'];

			if ($agreedValue instanceof ValueRef) {
				$this->assertValueRefValid(
					$write->collection,
					$field,
					$agreedValue,
					$write->operation,
					$activeDeletesByHash,
					$activeWritesByHash,
				);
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
				if (! ValueEquality::equals($concretePrimary, $concreteAgreed)) {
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
	 * @param array<string, true> $activeDeletesByHash
	 * @param array<string, PlannedWrite> $activeWritesByHash
	 */
	private function assertValueRefValid(
		CollectionInterface $targetCollection,
		string $targetField,
		ValueRef $ref,
		RowEffectOperation $operation,
		array $activeDeletesByHash,
		array $activeWritesByHash,
	): void {
		$source = $ref->getRecord();
		$sourceHash = $source->getStateHash();
		$sourceField = $ref->getField();

		if (
			($operation === RowEffectOperation::Insert || $operation === RowEffectOperation::Update)
			&& ($source->isRemoved() || isset($activeDeletesByHash[$sourceHash]))
		) {
			throw new StateException(sprintf(
				"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
				$sourceHash,
				$source->getCollection()->getName(),
			));
		}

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
		ValueRefEquivalence $equivalence,
	): string {
		ksort($fields);
		$tokens = [];

		foreach ($fields as $field => $value) {
			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if ($known) {
				$tokens[$field] = ['c', $this->canonicalValueToken($concrete)];
			} elseif ($value instanceof ValueRef) {
				[$bound, $boundValue] = $equivalence->getConcreteBinding($value);
				if ($bound) {
					$tokens[$field] = ['c', $this->canonicalValueToken($boundValue)];
				} else {
					$tokens[$field] = ['e', $equivalence->representative($value)];
				}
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
			$value instanceof DateTimeInterface => [
				'datetime',
				DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
			],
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
