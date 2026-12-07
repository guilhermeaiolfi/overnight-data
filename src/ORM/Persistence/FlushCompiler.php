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
use function ON\Data\Query\x;
use UnitEnum;

final class FlushCompiler
{
	public function __construct(
		private readonly RecordPersistencePlanner $recordPlanner = new RecordPersistencePlanner(),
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
				$collected[] = [
					'effect' => $effect,
					'origin' => $origin,
					'order' => $orderIndex++,
					'fromRecordNewInsert' => $record->isNew(),
				];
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

				$collected[] = [
					'effect' => $effect,
					'origin' => $origin,
					'order' => $orderIndex++,
					'fromRecordNewInsert' => false,
				];
			}
		}

		if ($collected === []) {
			return new FlushPlan($changeSet, [], $keylessRemovals, $noOpCleanRecords);
		}

		$plannedValuesByHash = [];
		foreach ($changeSet->getAllRecords() as $snapshot) {
			$plannedValuesByHash[$snapshot->getStateHash()] = $snapshot->getValues();
		}

		/** @var array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash */
		$activeRecordEffectsByHash = [];
		foreach ($collected as $item) {
			$target = $item['effect']->getTarget();
			if (! $target->isRecord()) {
				continue;
			}

			$record = $target->getRecord();
			if ($record === null) {
				continue;
			}

			$hash = $record->getStateHash();
			$activeRecordEffectsByHash[$hash][] = $item;
			$op = $item['effect']->getOperation();
			if ($op === RowEffectOperation::Insert || $op === RowEffectOperation::Update) {
				foreach ($item['effect']->getValues() as $field => $value) {
					$existing = $plannedValuesByHash[$hash][$field] ?? null;
					if (! array_key_exists($field, $plannedValuesByHash[$hash]) || ($existing === null && $value !== null) || ! $item['fromRecordNewInsert']) {
						$plannedValuesByHash[$hash][$field] = $value;
					}
				}
			}
		}

		/** @var array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool, evictOnZeroRows: bool}>> $buckets */
		$buckets = [];
		/** @var array<string, string> $uniqueKeyMap */
		$uniqueKeyMap = [];
		/** @var array<string, array<string, mixed>> $uniqueIdentityByBucket */
		$uniqueIdentityByBucket = [];

		foreach ($collected as $item) {
			$effect = $item['effect'];
			$target = $effect->getTarget();

			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);
				$bucketKey = 'r:' . $record->getStateHash();
				$buckets[$bucketKey][] = $item + ['evictOnZeroRows' => false];

				continue;
			}

			$collection = $target->getCollection();
			$fields = $target->getFields();
			$matches = $this->findMatchingTrackedRecords($collection, $fields, $changeSet, $plannedValuesByHash, $activeRecordEffectsByHash);

			if (count($matches) > 1) {
				throw new StateException(sprintf(
					"Ambiguous unique row target for collection '%s' (%s): multiple tracked records match.",
					$collection->getName(),
					$item['origin'],
				));
			}

			$signature = $this->canonicalUniqueSignature($collection, $fields, $plannedValuesByHash, $activeRecordEffectsByHash);

			if (count($matches) === 1) {
				$match = $matches[0]['record'];
				$matchedOnOriginal = $matches[0]['matchedOnOriginal'];
				$matchHash = $match->getStateHash();
				$op = $effect->getOperation();

				if ($op === RowEffectOperation::Delete) {
					$bucketKey = 'r:' . $matchHash;
					$guardedEffect = $this->addTupleGuardsForKeyedRecord(
						$effect,
						$match,
						$fields,
						$matchedOnOriginal,
						$plannedValuesByHash,
						$activeRecordEffectsByHash,
					);
					$buckets[$bucketKey][] = [
						'effect' => $guardedEffect,
						'origin' => $item['origin'],
						'order' => $item['order'],
						'fromRecordNewInsert' => false,
						'evictOnZeroRows' => true,
					];
					$uniqueKeyMap[$signature] = $bucketKey;

					continue;
				}

				if ($op === RowEffectOperation::Insert) {
					if ($match->isNew() || ! $match->isClean() || isset($activeRecordEffectsByHash[$matchHash])) {
						$bucketKey = 'r:' . $matchHash;
						$buckets[$bucketKey][] = $item + ['evictOnZeroRows' => false];
						$uniqueKeyMap[$signature] = $bucketKey;

						continue;
					}
				} else {
					$bucketKey = 'r:' . $matchHash;
					$guardedEffect = $this->addTupleGuardsForKeyedRecord(
						$effect,
						$match,
						$fields,
						$matchedOnOriginal,
						$plannedValuesByHash,
						$activeRecordEffectsByHash,
					);
					$buckets[$bucketKey][] = [
						'effect' => $guardedEffect,
						'origin' => $item['origin'],
						'order' => $item['order'],
						'fromRecordNewInsert' => false,
						'evictOnZeroRows' => false,
					];
					$uniqueKeyMap[$signature] = $bucketKey;

					continue;
				}
			} else {
				$this->assertNoBlindPrimaryKeyAmbiguity(
					$collection,
					$fields,
					$effect,
					$item['origin'],
					$changeSet,
					$plannedValuesByHash,
					$activeRecordEffectsByHash,
				);
			}

			$uniqueKeyMap[$signature] = $signature;
			$uniqueIdentityByBucket[$signature] ??= $fields;
			$buckets[$signature][] = $item + ['evictOnZeroRows' => false];
		}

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
			$collection = $items[0]['effect']->getCollection();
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
			$nodeEffects[$bucketKey] = array_map(static fn (array $entry): RowEffect => $entry['effect'], $items);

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

		$sortedKeys = $this->orderNodes(
			$plannedNodes,
			$nodeEffects,
			$nodeOrder,
			$uniqueKeyMap,
			$plannedValuesByHash,
			$activeRecordEffectsByHash,
		);

		$writes = [];
		foreach ($sortedKeys as $key) {
			$writes[] = $plannedNodes[$key];
		}

		return new FlushPlan($changeSet, $writes, $keylessRemovals, array_values(array_unique($noOpCleanRecords)));
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 * @return list<array{record: RecordSnapshot, matchedOnOriginal: bool}>
	 */
	private function findMatchingTrackedRecords(
		CollectionInterface $collection,
		array $fields,
		ChangeSet $changeSet,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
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
				if ($this->fieldsMatchValueMap($fields, $planned, $plannedValuesByHash, $activeRecordEffectsByHash, allowSymbolicRefs: true)) {
					$matches[] = ['record' => $tracked, 'matchedOnOriginal' => false];
				}

				continue;
			}

			$original = $tracked->getOriginalValues();
			if ($this->fieldsMatchValueMap($fields, $original, $plannedValuesByHash, $activeRecordEffectsByHash, allowSymbolicRefs: false)) {
				$matches[] = ['record' => $tracked, 'matchedOnOriginal' => true];

				continue;
			}

			if (($tracked->isDirty() || isset($activeRecordEffectsByHash[$hash])) && ! $tracked->isRemoved()) {
				if ($this->fieldsMatchValueMap($fields, $planned, $plannedValuesByHash, $activeRecordEffectsByHash, allowSymbolicRefs: true)) {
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
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 */
	private function fieldsMatchValueMap(
		array $targetFields,
		array $recordFields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		bool $allowSymbolicRefs,
	): bool {
		foreach ($targetFields as $field => $targetValue) {
			if (! array_key_exists($field, $recordFields)) {
				return false;
			}

			$recordValue = $recordFields[$field];
			if ($allowSymbolicRefs && $recordValue instanceof ValueRef && $targetValue instanceof ValueRef && $recordValue->equals($targetValue)) {
				continue;
			}

			[$knownRecord, $concreteRecord] = $this->resolveKnownValue($recordValue, $plannedValuesByHash, $activeRecordEffectsByHash);
			[$knownTarget, $concreteTarget] = $this->resolveKnownValue($targetValue, $plannedValuesByHash, $activeRecordEffectsByHash);
			if (! $knownRecord || ! $knownTarget || ! $this->valuesEqual($concreteRecord, $concreteTarget)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 */
	private function addTupleGuardsForKeyedRecord(
		RowEffect $effect,
		RecordSnapshot $match,
		array $fields,
		bool $matchedOnOriginal,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): RowEffect {
		$key = $match->getKey();
		if ($key === null) {
			return $effect;
		}

		$pkValues = $key->getValues();
		$guardConditions = [];
		foreach ($fields as $field => $targetValue) {
			if (array_key_exists($field, $pkValues)) {
				continue;
			}

			if ($matchedOnOriginal && $match->hasOriginalValue($field)) {
				$guardValue = $match->getOriginalValue($field);
			} else {
				[$known, $concrete] = $this->resolveKnownValue($targetValue, $plannedValuesByHash, $activeRecordEffectsByHash);
				if (! $known) {
					continue;
				}
				$guardValue = $concrete;
			}

			$fieldRef = $effect->field($field);
			$guardConditions[] = $guardValue === null ? x()->isNull($fieldRef) : $fieldRef->eq($guardValue);
		}

		return $guardConditions === [] ? $effect : $effect->where(...$guardConditions);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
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

			$otherOrigin = $activeRecordEffectsByHash[$hash][0]['origin'];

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
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 */
	private function hasUnresolvedValueRefToNewRecord(
		array $fields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): bool {
		foreach ($fields as $value) {
			if (! $value instanceof ValueRef) {
				continue;
			}

			if (! $value->getRecord()->isNew()) {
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
	 * @param list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool, evictOnZeroRows: bool}> $items
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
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
			match ($item['effect']->getOperation()) {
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
				$inserts[0]['origin'],
				$deletes[0]['origin'],
			));
		}

		if ($inserts !== [] && $updates !== [] && ($snapshot === null || ! $snapshot->isNew())) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s' row '%s': insert from %s conflicts with update from %s.",
				$collection->getName(),
				$rowLabel,
				$inserts[0]['origin'],
				$updates[0]['origin'],
			));
		}

		if ($deletes !== [] && $updates !== []) {
			foreach ($updates as $updateItem) {
				$this->assertNoOpAgainstDeletion(
					$collection,
					$snapshot,
					$updateItem['effect'],
					$deletes[0]['origin'],
					$updateItem['origin'],
					$plannedValuesByHash,
					$activeRecordEffectsByHash,
				);
			}
		} elseif ($snapshot !== null && $snapshot->isRemoved() && $updates !== []) {
			foreach ($updates as $updateItem) {
				$this->assertNoOpAgainstDeletion(
					$collection,
					$snapshot,
					$updateItem['effect'],
					$this->recordOrigin($snapshot),
					$updateItem['origin'],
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

		$expected = $items[0]['effect']->getExpectedAffectedRows();
		$origins = [$items[0]['origin']];
		$minOrder = $items[0]['order'];
		$evictOnZeroRows = $items[0]['evictOnZeroRows'];
		$conditions = [];
		$rawAgreements = [];

		foreach ($items as $index => $item) {
			$effect = $item['effect'];
			if ($index > 0) {
				$origins[] = $item['origin'];
				$minOrder = min($minOrder, $item['order']);
				$evictOnZeroRows = $evictOnZeroRows || $item['evictOnZeroRows'];
				$mergedExpected = $expected->intersect($effect->getExpectedAffectedRows());
				if ($mergedExpected === null) {
					throw new StateException(sprintf(
						"Conflicting expected affected-row counts on collection '%s' row '%s' between %s (%s) and %s (%s).",
						$collection->getName(),
						$rowLabel,
						$items[0]['origin'],
						$expected->describe(),
						$item['origin'],
						$effect->getExpectedAffectedRows()->describe(),
					));
				}
				$expected = $mergedExpected;
			}

			foreach ($effect->getConditions() as $condition) {
				$conditions[] = [
					'condition' => $condition,
					'fieldSource' => $effect->getFieldSource(),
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

		if ($operation === RowEffectOperation::Update && $snapshot !== null) {
			$key = $snapshot->getKey();
			if ($key === null) {
				throw new InvalidCommandException(sprintf(
					"Dirty record for collection '%s' cannot be planned without a key.",
					$collection->getName(),
				));
			}

			foreach ($key->getValues() as $pkField => $pkValue) {
				if (! array_key_exists($pkField, $mergedValues)) {
					continue;
				}

				[$known, $concrete] = $this->resolveKnownValue($mergedValues[$pkField], $plannedValuesByHash, $activeRecordEffectsByHash);
				if ($known && $this->valuesEqual($pkValue, $concrete)) {
					unset($mergedValues[$pkField]);

					continue;
				}

				throw new StateException(sprintf(
					"Cannot edit primary key field '%s.%s' on existing record via %s.",
					$collection->getName(),
					$pkField,
					$fieldOrigins[$pkField],
				));
			}

			$mergedValues = $this->stripNoOpUpdates(
				$snapshot,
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
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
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
			if ($known && $snapshot->hasOriginalValue($field) && $this->valuesEqual($snapshot->getOriginalValue($field), $concrete)) {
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
	 * @param list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool, evictOnZeroRows: bool}> $items
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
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
			$effect = $item['effect'];
			if ($effect->getOperation() === RowEffectOperation::Delete) {
				continue;
			}

			foreach ($effect->getValues() as $field => $value) {
				if (! array_key_exists($field, $merged)) {
					$merged[$field] = $value;
					$fieldOrigins[$field] = $item['origin'];
					$placeholders[$field] = $item['fromRecordNewInsert'] && $value === null;

					continue;
				}

				if ($placeholders[$field] === true) {
					$merged[$field] = $value;
					if ($value !== null) {
						$fieldOrigins[$field] = $item['origin'];
						$placeholders[$field] = false;
					}

					continue;
				}

				if ($item['fromRecordNewInsert'] && $value === null) {
					continue;
				}

				$existing = $merged[$field];
				if ($existing instanceof ValueRef && $value instanceof ValueRef && $existing->equals($value)) {
					continue;
				}

				[$knownExisting, $concreteExisting] = $this->resolveKnownValue($existing, $plannedValuesByHash, $activeRecordEffectsByHash);
				[$knownNext, $concreteNext] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeRecordEffectsByHash);

				if ($knownExisting && $knownNext && $this->valuesEqual($concreteExisting, $concreteNext)) {
					continue;
				}

				throw new StateException(sprintf(
					"Conflicting writes to '%s.%s' on row '%s' between %s and %s.",
					$collection->getName(),
					$field,
					$rowLabel,
					$fieldOrigins[$field],
					$item['origin'],
				));
			}
		}

		return [$merged, $fieldOrigins];
	}

	/**
	 * @param array<string, mixed> $mergedValues
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 * @return array<string, mixed>
	 */
	private function stripNoOpUpdates(
		RecordSnapshot $snapshot,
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
			if ($known && $snapshot->hasOriginalValue($field) && $this->valuesEqual($snapshot->getOriginalValue($field), $concrete)) {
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
		foreach ([...array_keys($write->values), ...array_keys($write->uniqueIdentity)] as $field) {
			$field = (string) $field;
			$value = $write->values[$field] ?? $write->uniqueIdentity[$field] ?? null;
			if (! $value instanceof ValueRef) {
				continue;
			}

			$source = $value->getRecord();
			$sourceHash = $source->getStateHash();
			$sourceField = $value->getField();

			if (
				($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update)
				&& ($source->isRemoved() || isset($activeDeletesByHash[$sourceHash]))
			) {
				throw new StateException(sprintf(
					"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
					$sourceHash,
					$source->getCollection()->getName(),
				));
			}

			if ($source->isNew()) {
				continue;
			}

			if ($value->isResolved()) {
				continue;
			}

			$sourceWrite = $activeWritesByHash[$sourceHash] ?? null;
			if ($sourceWrite !== null && (array_key_exists($sourceField, $sourceWrite->values) || $this->isGeneratedField($sourceWrite->collection, $sourceField, $sourceWrite->operation))) {
				continue;
			}

			throw new StateException(sprintf(
				"Cannot plan write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
				$write->collection->getName(),
				$field,
				$sourceHash,
				$source->getCollection()->getName(),
				$sourceField,
			));
		}
	}

	/**
	 * @param list<array{field: string, value: mixed}> $rawAgreements
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 * @param array<string, PlannedWrite> $activeWritesByHash
	 * @return list<array{field: string, value: mixed}>
	 */
	private function resolveValueAgreements(
		PlannedWrite $write,
		array $rawAgreements,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		array $activeWritesByHash,
	): array {
		$deferred = [];

		foreach ($rawAgreements as $agreement) {
			$field = $agreement['field'];
			$agreedValue = $agreement['value'];

			if ($agreedValue instanceof ValueRef) {
				$source = $agreedValue->getRecord();
				$sourceHash = $source->getStateHash();
				if (
					($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update)
					&& ($source->isRemoved() || ($activeWritesByHash[$sourceHash]->operation ?? null) === RowEffectOperation::Delete)
				) {
					throw new StateException(sprintf(
						"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
						$sourceHash,
						$source->getCollection()->getName(),
					));
				}

				if (! $source->isNew() && ! $agreedValue->isResolved()) {
					$sourceWrite = $activeWritesByHash[$sourceHash] ?? null;
					if ($sourceWrite === null || (! array_key_exists($agreedValue->getField(), $sourceWrite->values) && ! $this->isGeneratedField($sourceWrite->collection, $agreedValue->getField(), $sourceWrite->operation))) {
						throw new StateException(sprintf(
							"Cannot plan write to '%s.%s': existing record '%s' in collection '%s' is missing required key field '%s'.",
							$write->collection->getName(),
							$field,
							$sourceHash,
							$source->getCollection()->getName(),
							$agreedValue->getField(),
						));
					}
				}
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
				if (! $this->valuesEqual($concretePrimary, $concreteAgreed)) {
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
	 * @param array<string, PlannedWrite> $nodes
	 * @param array<string, list<RowEffect>> $nodeEffects
	 * @param array<string, int> $nodeOrder
	 * @param array<string, string> $uniqueKeyMap
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 * @return list<string>
	 */
	private function orderNodes(
		array $nodes,
		array $nodeEffects,
		array $nodeOrder,
		array $uniqueKeyMap,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): array {
		if ($nodes === []) {
			return [];
		}

		/** @var array<string, array<string, true>> $hardEdges */
		$hardEdges = [];
		/** @var array<string, array<string, true>> $valueRefEdges */
		$valueRefEdges = [];
		/** @var list<array{0: string, 1: string}> $softCandidates */
		$softCandidates = [];

		$resolveTargetKey = static function (RowTarget $target) use ($uniqueKeyMap, $plannedValuesByHash, $activeRecordEffectsByHash): string {
			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);

				return 'r:' . $record->getStateHash();
			}

			$signature = self::canonicalUniqueSignatureStatic(
				$target->getCollection(),
				$target->getFields(),
				$plannedValuesByHash,
				$activeRecordEffectsByHash,
			);

			return $uniqueKeyMap[$signature] ?? $signature;
		};

		foreach ($nodes as $bucketKey => $node) {
			foreach ($nodeEffects[$bucketKey] as $effect) {
				foreach ($effect->getAfter() as $afterTarget) {
					$depKey = $resolveTargetKey($afterTarget);
					if ($depKey !== $bucketKey && isset($nodes[$depKey])) {
						$hardEdges[$depKey][$bucketKey] = true;
					}
				}

				foreach ($effect->getBefore() as $beforeTarget) {
					$afterKey = $resolveTargetKey($beforeTarget);
					if ($afterKey !== $bucketKey && isset($nodes[$afterKey])) {
						$hardEdges[$bucketKey][$afterKey] = true;
					}
				}
			}

			$allValues = [...array_values($node->values), ...array_values($node->uniqueIdentity)];
			foreach ($node->deferredValueAgreements as $agreement) {
				$allValues[] = $agreement['value'];
			}

			foreach ($allValues as $value) {
				if (! $value instanceof ValueRef) {
					continue;
				}

				$srcRecord = $value->getRecord();
				$srcKey = 'r:' . $srcRecord->getStateHash();
				if (! isset($nodes[$srcKey])) {
					continue;
				}

				$srcField = $value->getField();
				$srcWrite = $nodes[$srcKey];

				if ($srcKey === $bucketKey) {
					if ($this->isFieldDeferredOnWrite($srcField, $srcWrite)) {
						throw new StateException(sprintf(
							"Circular unresolved key dependency on '%s' record '%s'.",
							$node->collection->getName(),
							$srcRecord->getStateHash(),
						));
					}

					continue;
				}

				if ($this->isFieldDeferredOnWrite($srcField, $srcWrite)) {
					$hardEdges[$srcKey][$bucketKey] = true;
					$valueRefEdges[$srcKey][$bucketKey] = true;
				} else {
					$softCandidates[] = [$srcKey, $bucketKey];
				}
			}
		}

		$this->assertAcyclic($hardEdges, $valueRefEdges);

		$edges = $hardEdges;
		foreach ($softCandidates as [$srcKey, $dstKey]) {
			if (isset($edges[$srcKey][$dstKey]) || $this->canReach($dstKey, $srcKey, $edges)) {
				continue;
			}

			$edges[$srcKey][$dstKey] = true;
		}

		$inDegree = [];
		foreach (array_keys($nodes) as $key) {
			$inDegree[$key] = 0;
		}
		foreach ($edges as $targets) {
			foreach ($targets as $to => $_) {
				++$inDegree[$to];
			}
		}

		$sortWave = static function (array &$wave) use ($nodes, $nodeOrder): void {
			usort($wave, static function (string $left, string $right) use ($nodes, $nodeOrder): int {
				$leftUnique = $nodes[$left]->record === null ? 1 : 0;
				$rightUnique = $nodes[$right]->record === null ? 1 : 0;

				return ($leftUnique <=> $rightUnique) ?: ($nodeOrder[$left] <=> $nodeOrder[$right]);
			});
		};

		$wave = [];
		foreach ($inDegree as $key => $deg) {
			if ($deg === 0) {
				$wave[] = $key;
			}
		}
		$sortWave($wave);

		$ordered = [];
		while ($wave !== []) {
			$nextWave = [];
			foreach ($wave as $key) {
				$ordered[] = $key;
				foreach (array_keys($edges[$key] ?? []) as $next) {
					if (--$inDegree[$next] === 0) {
						$nextWave[] = $next;
					}
				}
			}
			$sortWave($nextWave);
			$wave = $nextWave;
		}

		return $ordered;
	}

	private function isFieldDeferredOnWrite(string $field, PlannedWrite $write): bool
	{
		if ($write->operation === RowEffectOperation::Insert) {
			if (! array_key_exists($field, $write->values)) {
				return true;
			}

			$val = $write->values[$field];

			return $val === null || $val instanceof ValueRef;
		}

		if ($write->operation === RowEffectOperation::Update) {
			return array_key_exists($field, $write->values) || $this->isGeneratedField($write->collection, $field, RowEffectOperation::Update);
		}

		return false;
	}

	private function isGeneratedField(CollectionInterface $collection, string $fieldName, RowEffectOperation $operation): bool
	{
		$field = $collection->getField($fieldName);
		if ($field === null) {
			return false;
		}

		return match ($operation) {
			RowEffectOperation::Insert => $field->isGeneratedWhen(When::INSERT),
			RowEffectOperation::Update => $field->isGeneratedWhen(When::UPDATE),
			RowEffectOperation::Delete => false,
		};
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 * @param array<string, array<string, true>> $valueRefEdges
	 */
	private function assertAcyclic(array $edges, array $valueRefEdges): void
	{
		$state = [];
		$parent = [];

		foreach (array_keys($edges) as $node) {
			if (! isset($state[$node])) {
				$this->visitCycleCheck($node, $edges, $valueRefEdges, $state, $parent);
			}
		}
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 * @param array<string, array<string, true>> $valueRefEdges
	 * @param array<string, int> $state
	 * @param array<string, string> $parent
	 */
	private function visitCycleCheck(
		string $node,
		array $edges,
		array $valueRefEdges,
		array &$state,
		array &$parent,
	): void {
		$state[$node] = 1;

		foreach (array_keys($edges[$node] ?? []) as $next) {
			$nextState = $state[$next] ?? 0;
			if ($nextState === 1) {
				$hasRefEdge = isset($valueRefEdges[$node][$next]);
				$cursor = $node;
				while ($cursor !== $next && isset($parent[$cursor])) {
					$prev = $parent[$cursor];
					if (isset($valueRefEdges[$prev][$cursor])) {
						$hasRefEdge = true;
					}
					$cursor = $prev;
				}

				if ($hasRefEdge) {
					throw new StateException('Circular unresolved generated-key dependency detected across relation edits.');
				}

				throw new InvalidCommandException('Cannot flush records because planned writes form a cyclic ordering dependency.');
			}

			if ($nextState === 0) {
				$parent[$next] = $node;
				$this->visitCycleCheck($next, $edges, $valueRefEdges, $state, $parent);
			}
		}

		$state[$node] = 2;
	}

	/**
	 * @param array<string, array<string, true>> $edges
	 */
	private function canReach(string $start, string $target, array $edges): bool
	{
		if ($start === $target) {
			return true;
		}

		$visited = [$start => true];
		$queue = [$start];
		while ($queue !== []) {
			$current = array_shift($queue);
			foreach (array_keys($edges[$current] ?? []) as $next) {
				if ($next === $target) {
					return true;
				}
				if (! isset($visited[$next])) {
					$visited[$next] = true;
					$queue[] = $next;
				}
			}
		}

		return false;
	}

	/**
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 * @param array<string, true> $visiting
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolveKnownValue(
		mixed $value,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
		array $visiting = [],
	): array {
		return self::resolveKnownValueStatic($value, $plannedValuesByHash, $activeRecordEffectsByHash, $visiting);
	}

	/**
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 * @param array<string, true> $visiting
	 * @return array{0: bool, 1: mixed}
	 */
	private static function resolveKnownValueStatic(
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
				if ($entry['effect']->getOperation() === RowEffectOperation::Update) {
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
			return self::resolveKnownValueStatic($candidate, $plannedValuesByHash, $activeRecordEffectsByHash, $visiting);
		}

		return [true, $candidate];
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

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 */
	private function canonicalUniqueSignature(
		CollectionInterface $collection,
		array $fields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): string {
		return self::canonicalUniqueSignatureStatic($collection, $fields, $plannedValuesByHash, $activeRecordEffectsByHash);
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, list<array{effect: RowEffect, origin: string, order: int, fromRecordNewInsert: bool}>> $activeRecordEffectsByHash
	 */
	private static function canonicalUniqueSignatureStatic(
		CollectionInterface $collection,
		array $fields,
		array $plannedValuesByHash,
		array $activeRecordEffectsByHash,
	): string {
		ksort($fields);
		$tokens = [];

		foreach ($fields as $field => $value) {
			[$known, $concrete] = self::resolveKnownValueStatic($value, $plannedValuesByHash, $activeRecordEffectsByHash);
			if ($known) {
				$tokens[$field] = ['c', self::canonicalValueToken($concrete)];
			} elseif ($value instanceof ValueRef) {
				$tokens[$field] = ['r', $value->getRecord()->getStateHash(), $value->getField()];
			} else {
				$tokens[$field] = ['c', self::canonicalValueToken($value)];
			}
		}

		return 'u:' . $collection->getName() . ':' . json_encode($tokens, JSON_THROW_ON_ERROR);
	}

	private static function canonicalValueToken(mixed $value): mixed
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
			is_array($value) => ['array', array_map(self::canonicalValueToken(...), $value)],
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
