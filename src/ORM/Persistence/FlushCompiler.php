<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use BackedEnum;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\Internal\FlushWriteOrderer;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\RelationChange;
use UnitEnum;

/**
 * @phpstan-type CollectedWrite array{
 *   effect: RowEffect,
 *   origin: string,
 *   order: int,
 *   fromRecordNewInsert: bool,
 *   relationOwnerHash: ?string,
 * }
 */
final class FlushCompiler
{
	public function __construct(
		private readonly FlushPlanValidator $validator = new FlushPlanValidator(),
	) {
	}

	public function compile(ChangeSet $changeSet, ?FlushPlanTransformerInterface $transformer = null): FlushPlan
	{
		/** @var list<CollectedWrite> $collected */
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
			foreach ($this->planRecord($record) as $effect) {
				$collected[] = [
					'effect' => $effect,
					'origin' => $origin,
					'order' => $orderIndex++,
					'fromRecordNewInsert' => $record->isNew(),
					'relationOwnerHash' => null,
				];
			}
		}

		foreach ($changeSet->getRelationChanges() as $relationChange) {
			$relation = RelationPersistencePlanner::resolveRelation($relationChange);
			$planner = RelationPersistencePlanner::resolvePlanner($relation);
			$origin = $this->relationOrigin($relationChange);

			foreach ($planner->plan($relation, $relationChange) as $effect) {
				if ($effect->target->isRecord()) {
					$targetRecord = $effect->record;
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
					'relationOwnerHash' => $relationChange->getOwner()->getStateHash(),
				];
			}
		}

		if ($collected === [] && $transformer === null) {
			$plan = new FlushPlan($changeSet, [], $keylessRemovals, $noOpCleanRecords);
			$this->validator->validate($plan);

			return $plan;
		}

		$initialEntries = [];
		/** @var list<array{collection: string, field: string, ref: ValueRef, baseline: mixed}> $strippedRefs */
		$strippedRefs = [];

		if ($collected !== []) {
			[$plannedValuesByHash, $activeRecordEffectsByHash] = $this->buildPlannedStateMaps($changeSet, $collected);
			$initialUpdateHashes = $this->extractActiveUpdateHashes($activeRecordEffectsByHash);

			[$buckets, $uniqueIdentityByBucket] = $this->bucketEffects(
				$collected,
				$plannedValuesByHash,
				$initialUpdateHashes,
			);

			foreach ($buckets as $bucketKey => $items) {
				$snapshot = str_starts_with($bucketKey, 'r:') ? $changeSet->getRecord(substr($bucketKey, 2)) : null;
				$collection = $items[0]['effect']->collection;
				$uniqueIdentity = $uniqueIdentityByBucket[$bucketKey] ?? [];

				$compiled = $this->mergeBucket(
					$bucketKey,
					$collection,
					$snapshot,
					$uniqueIdentity,
					$items,
					$plannedValuesByHash,
					$initialUpdateHashes,
					$strippedRefs,
				);

				if ($compiled === null) {
					if ($snapshot !== null && $snapshot->isDirty()) {
						$noOpCleanRecords[] = $snapshot->getStateHash();
					}

					continue;
				}

				[$write, $minOrder] = $compiled;
				$write->assertExecutableTarget();

				$initialEntries[] = [
					'write' => $write,
					'order' => $minOrder,
					'hasRelationOrigin' => $write->relationOwnerHash !== null,
				];
			}
		}

		$draft = FlushDraft::create($changeSet, $initialEntries, $orderIndex);
		$transformer?->transform($draft);

		$suppressedHashes = $draft->getSuppressedRecordHashes();

		if ($draft->isEmpty()) {
			$filteredNoOpClean = $this->filterNoOpCleanRecords($noOpCleanRecords, $suppressedHashes, []);
			$plan = new FlushPlan(
				$changeSet,
				[],
				$keylessRemovals,
				$filteredNoOpClean,
				array_keys($suppressedHashes),
			);
			$this->validator->validate($plan);

			return $plan;
		}

		$plannedValuesByHash = [];
		foreach ($changeSet->getAllRecords() as $snapshot) {
			$hash = $snapshot->getStateHash();
			$plannedValuesByHash[$hash] = isset($suppressedHashes[$hash])
				? ($snapshot->isNew() ? [] : $snapshot->getOriginalValues())
				: $snapshot->getValues();
		}

		/** @var array<string, true> $activeUpdateHashes */
		$activeUpdateHashes = [];
		/** @var array<string, true> $activeDeletesByHash */
		$activeDeletesByHash = [];

		foreach ($keylessRemovals as $hash) {
			$activeDeletesByHash[$hash] = true;
		}

		foreach ($draft->getEntries() as $entry) {
			$write = $entry['write'];
			if ($write->record === null) {
				continue;
			}

			$hash = $write->record->getStateHash();
			if ($write->operation === RowEffectOperation::Update) {
				$activeUpdateHashes[$hash] = true;
			}

			if ($write->operation === RowEffectOperation::Delete || $write->removesRecord) {
				$activeDeletesByHash[$hash] = true;
			}

			if ($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update) {
				foreach ($write->values as $field => $value) {
					$plannedValuesByHash[$hash][$field] = $value;
				}
			}
		}

		if ($transformer !== null && $strippedRefs !== []) {
			foreach ($strippedRefs as $stripped) {
				$srcHash = $stripped['ref']->getRecord()->getStateHash();
				[$known, $concrete] = $this->resolveKnownValue(
					$stripped['ref'],
					$plannedValuesByHash,
					$activeUpdateHashes,
				);
				$expectedBaseline = $stripped['baseline'];
				if ($expectedBaseline instanceof ValueRef) {
					[$knownExpected, $concreteExpected] = $this->resolveKnownValue(
						$expectedBaseline,
						$plannedValuesByHash,
						$activeUpdateHashes,
					);
					if (! $knownExpected) {
						throw new StateException(sprintf(
							"Flush transform invalidated eliminated no-op write on '%s.%s'.",
							$stripped['collection'],
							$stripped['field'],
						));
					}
					$expectedBaseline = $concreteExpected;
				}

				if (isset($activeDeletesByHash[$srcHash]) || ! $known || $concrete !== $expectedBaseline) {
					throw new StateException(sprintf(
						"Flush transform invalidated eliminated no-op write on '%s.%s'.",
						$stripped['collection'],
						$stripped['field'],
					));
				}
			}
		}

		/** @var array<int, RowEffect> $plannedNodes */
		$plannedNodes = [];
		/** @var array<int, int> $nodeOrder */
		$nodeOrder = [];
		/** @var array<string, list<int>> $recordWriteIds */
		$recordWriteIds = [];
		/** @var array<string, list<int>> $uniqueWriteIds */
		$uniqueWriteIds = [];
		/** @var array<string, true> $activeRecordHashes */
		$activeRecordHashes = [];

		/** @var array<string, true> $insertedRecordHashes */
		$insertedRecordHashes = [];
		foreach ($draft->getEntries() as $entry) {
			$write = $entry['write'];
			if ($write->record !== null && $write->operation === RowEffectOperation::Insert) {
				$hash = $write->record->getStateHash();
				if (isset($insertedRecordHashes[$hash])) {
					throw new StateException(sprintf(
						"Flush draft contains duplicate inserts targeting record '%s' in collection '%s'.",
						$hash,
						$write->collection->getName(),
					));
				}
				$insertedRecordHashes[$hash] = true;
			}
		}

		foreach ($draft->getEntries() as $entry) {
			$id = $entry['id'];
			$write = $entry['write'];
			if (! ($write->record !== null && $write->record->isNew() && isset($insertedRecordHashes[$write->record->getStateHash()]))) {
				$write->assertExecutableTarget();
			}

			if ($write->record !== null) {
				$hash = $write->record->getStateHash();
				$activeRecordHashes[$hash] = true;
				$recordWriteIds[$hash][] = $id;
			} elseif ($write->uniqueIdentity !== []) {
				$signature = $this->canonicalUniqueSignature(
					$write->collection,
					$write->uniqueIdentity,
					$plannedValuesByHash,
					$activeUpdateHashes,
				);
				if (isset($uniqueWriteIds[$signature])) {
					throw new StateException(sprintf(
						"Flush draft contains duplicate writes targeting unique row '%s'.",
						$signature,
					));
				}
				$uniqueWriteIds[$signature] = [$id];
			}

			$plannedNodes[$id] = $write;
			$nodeOrder[$id] = $entry['order'];
		}

		foreach ($plannedNodes as $id => $node) {
			$deferred = $this->resolveValueAgreements(
				$node,
				$node->valueAgreements,
				$plannedValuesByHash,
				$activeUpdateHashes,
				$activeDeletesByHash,
			);
			if ($deferred !== $node->valueAgreements) {
				$plannedNodes[$id] = $node->withValueAgreements($deferred);
			}
		}

		$resolveTargetIds = function (RowTarget|int $target) use ($plannedNodes, $recordWriteIds, $uniqueWriteIds, $plannedValuesByHash, $activeUpdateHashes): array {
			if (is_int($target)) {
				return isset($plannedNodes[$target]) ? [$target] : [];
			}

			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);

				return $recordWriteIds[$record->getStateHash()] ?? [];
			}

			if ($target->isAnonymous()) {
				return [];
			}

			$signature = $this->canonicalUniqueSignature(
				$target->getCollection(),
				$target->getFields(),
				$plannedValuesByHash,
				$activeUpdateHashes,
			);

			return $uniqueWriteIds[$signature] ?? [];
		};

		$sortedIds = (new FlushWriteOrderer())->order($plannedNodes, $nodeOrder, $resolveTargetIds);

		$writes = [];
		foreach ($sortedIds as $id) {
			$writes[] = $plannedNodes[$id];
		}

		$filteredNoOpClean = $this->filterNoOpCleanRecords($noOpCleanRecords, $suppressedHashes, $activeRecordHashes);
		$plan = new FlushPlan(
			$changeSet,
			$writes,
			$keylessRemovals,
			$filteredNoOpClean,
			array_keys($suppressedHashes),
		);
		$this->validator->validate($plan);

		return $plan;
	}

	/**
	 * @return iterable<RowEffect>
	 */
	private function planRecord(RecordSnapshot $record): iterable
	{
		if ($record->isNew()) {
			yield RowEffect::insert($record, $record->getValues());

			return;
		}

		if ($record->isClean()) {
			return;
		}

		if ($record->isDirty()) {
			$dirty = $record->getDirtyValues();
			if ($dirty !== []) {
				yield RowEffect::update($record, $dirty);
			}

			return;
		}

		if ($record->isRemoved() && $record->hasKey()) {
			yield RowEffect::delete($record);
		}
	}

	/**
	 * @param list<string> $noOpCleanRecords
	 * @param array<string, true> $suppressedHashes
	 * @param array<string, true> $activeRecordHashes
	 * @return list<string>
	 */
	private function filterNoOpCleanRecords(
		array $noOpCleanRecords,
		array $suppressedHashes,
		array $activeRecordHashes,
	): array {
		$filtered = [];
		foreach (array_unique($noOpCleanRecords) as $hash) {
			if (isset($suppressedHashes[$hash]) || isset($activeRecordHashes[$hash])) {
				continue;
			}

			$filtered[] = $hash;
		}

		return $filtered;
	}

	/**
	 * @param list<CollectedWrite> $collected
	 * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<CollectedWrite>>}
	 */
	private function buildPlannedStateMaps(ChangeSet $changeSet, array $collected): array
	{
		$plannedValuesByHash = [];
		foreach ($changeSet->getAllRecords() as $snapshot) {
			$plannedValuesByHash[$snapshot->getStateHash()] = $snapshot->getValues();
		}

		/** @var array<string, list<CollectedWrite>> $activeRecordEffectsByHash */
		$activeRecordEffectsByHash = [];
		foreach ($collected as $item) {
			$effect = $item['effect'];
			$record = $effect->record;
			if ($record === null) {
				continue;
			}

			$hash = $record->getStateHash();
			$activeRecordEffectsByHash[$hash][] = $item;
			$op = $effect->operation;
			if ($op === RowEffectOperation::Insert || $op === RowEffectOperation::Update) {
				foreach ($effect->values as $field => $value) {
					$existing = $plannedValuesByHash[$hash][$field] ?? null;
					if (! array_key_exists($field, $plannedValuesByHash[$hash]) || ($existing === null && $value !== null) || ! $item['fromRecordNewInsert']) {
						$plannedValuesByHash[$hash][$field] = $value;
					}
				}
			}
		}

		return [$plannedValuesByHash, $activeRecordEffectsByHash];
	}

	/**
	 * @param array<string, list<CollectedWrite>> $activeRecordEffectsByHash
	 * @return array<string, true>
	 */
	private function extractActiveUpdateHashes(array $activeRecordEffectsByHash): array
	{
		$updateHashes = [];
		foreach ($activeRecordEffectsByHash as $hash => $entries) {
			foreach ($entries as $entry) {
				if ($entry['effect']->operation === RowEffectOperation::Update) {
					$updateHashes[$hash] = true;

					break;
				}
			}
		}

		return $updateHashes;
	}

	/**
	 * @param list<CollectedWrite> $collected
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @return array{
	 *   0: array<string, list<CollectedWrite>>,
	 *   1: array<string, array<string, mixed>>,
	 * }
	 */
	private function bucketEffects(
		array $collected,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
	): array {
		/** @var array<string, list<CollectedWrite>> $buckets */
		$buckets = [];
		/** @var array<string, array<string, mixed>> $uniqueIdentityByBucket */
		$uniqueIdentityByBucket = [];

		foreach ($collected as $item) {
			$target = $item['effect']->target;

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
				$activeUpdateHashes,
			);
			$uniqueIdentityByBucket[$signature] ??= $fields;
			$buckets[$signature][] = $item;
		}

		return [$buckets, $uniqueIdentityByBucket];
	}

	/**
	 * @param list<CollectedWrite> $items
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @param list<array{collection: string, field: string, ref: ValueRef, baseline: mixed}> $strippedRefs
	 * @return array{0: RowEffect, 1: int}|null
	 */
	private function mergeBucket(
		string $bucketKey,
		CollectionInterface $collection,
		?RecordSnapshot $snapshot,
		array $uniqueIdentity,
		array $items,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
		array &$strippedRefs,
	): ?array {
		$inserts = [];
		$updates = [];
		$deletes = [];

		foreach ($items as $item) {
			match ($item['effect']->operation) {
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
					$activeUpdateHashes,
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
					$activeUpdateHashes,
				);
			}

			return null;
		}

		$operation = match (true) {
			$deletes !== [] => RowEffectOperation::Delete,
			$inserts !== [] => RowEffectOperation::Insert,
			default => RowEffectOperation::Update,
		};

		$expected = $items[0]['effect']->expectedAffectedRows;
		$origins = [$items[0]['origin']];
		$relationOwnerHash = $items[0]['relationOwnerHash'];
		$minOrder = $items[0]['order'];

		foreach (array_slice($items, 1) as $item) {
			$origins[] = $item['origin'];
			$relationOwnerHash ??= $item['relationOwnerHash'];
			$minOrder = min($minOrder, $item['order']);
			$mergedExpected = $expected->intersect($item['effect']->expectedAffectedRows);
			if ($mergedExpected === null) {
				throw new StateException(sprintf(
					"Conflicting expected affected-row counts on collection '%s' row '%s' between %s (%s) and %s (%s).",
					$collection->getName(),
					$rowLabel,
					$items[0]['origin'],
					$expected->describe(),
					$item['origin'],
					$item['effect']->expectedAffectedRows->describe(),
				));
			}
			$expected = $mergedExpected;
		}

		if ($expected->accepts(0) && count($items) > 1) {
			$first = $items[0];
			$firstConditions = $first['effect']->conditions;
			foreach (array_slice($items, 1) as $other) {
				if ($firstConditions !== $other['effect']->conditions) {
					throw new StateException(sprintf(
						"Conflicting conditional writes on collection '%s' row '%s': cannot merge independently guarded optional effects from %s and %s.",
						$collection->getName(),
						$rowLabel,
						$first['origin'],
						$other['origin'],
					));
				}
			}
		}

		$conditions = [];
		$rawAgreements = [];
		$before = [];
		$after = [];
		$fieldSource = null;

		foreach ($items as $item) {
			$effect = $item['effect'];
			if ($fieldSource === null && $effect->conditions !== []) {
				$fieldSource = $effect->getFieldSource();
			}

			foreach ($effect->conditions as $condition) {
				$conditions[] = $condition;
			}

			foreach ($effect->valueAgreements as $agreement) {
				$rawAgreements[] = $agreement;
			}

			foreach ($effect->before as $target) {
				$before[] = $target;
			}

			foreach ($effect->after as $target) {
				$after[] = $target;
			}
		}

		$fieldSource ??= $items[0]['effect']->getFieldSource();

		$mergedValues = [];
		$fieldOrigins = [];

		if ($operation !== RowEffectOperation::Delete) {
			[$mergedValues, $fieldOrigins] = $this->mergeValues(
				$collection,
				$rowLabel,
				$items,
				$plannedValuesByHash,
				$activeUpdateHashes,
				$rawAgreements,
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
				$collection->getName(),
				$baselineValues,
				$mergedValues,
				$plannedValuesByHash,
				$activeUpdateHashes,
				$strippedRefs,
			);

			if ($mergedValues === []) {
				return null;
			}
		}

		if ($operation === RowEffectOperation::Delete && $snapshot !== null && ! $snapshot->hasKey()) {
			return null;
		}

		$target = $snapshot !== null
			? RowTarget::record($snapshot)
			: ($uniqueIdentity !== [] ? RowTarget::unique($collection, $uniqueIdentity) : RowTarget::collection($collection));

		return [
			new RowEffect(
				$operation,
				$target,
				$mergedValues,
				$conditions,
				$expected,
				$fieldSource,
				$after,
				$before,
				$rawAgreements,
				array_values(array_unique($origins)),
				$fieldOrigins,
				relationOwnerHash: $relationOwnerHash,
			),
			$minOrder,
		];
	}

	/**
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 */
	private function assertNoOpAgainstDeletion(
		CollectionInterface $collection,
		?RecordSnapshot $snapshot,
		RowEffect $updateEffect,
		string $deleteOrigin,
		string $updateOrigin,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
	): void {
		if ($snapshot === null) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s': delete from %s conflicts with update from %s.",
				$collection->getName(),
				$deleteOrigin,
				$updateOrigin,
			));
		}

		foreach ($updateEffect->values as $field => $value) {
			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);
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
	 * @param list<CollectedWrite> $items
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @param list<array{field: string, value: mixed}> $rawAgreements
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function mergeValues(
		CollectionInterface $collection,
		string $rowLabel,
		array $items,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
		array &$rawAgreements,
	): array {
		$merged = [];
		$fieldOrigins = [];
		$placeholders = [];

		foreach ($items as $item) {
			$effect = $item['effect'];
			if ($effect->operation === RowEffectOperation::Delete) {
				continue;
			}

			foreach ($effect->values as $field => $value) {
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

				[$knownExisting, $concreteExisting] = $this->resolveKnownValue($existing, $plannedValuesByHash, $activeUpdateHashes);
				[$knownNext, $concreteNext] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);

				if ($knownExisting && $knownNext && $concreteExisting === $concreteNext) {
					if ($existing instanceof ValueRef || $value instanceof ValueRef) {
						$rawAgreements[] = ['field' => (string) $field, 'value' => $value];
					}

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
	 * @param array<string, mixed> $baselineValues
	 * @param array<string, mixed> $mergedValues
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @param list<array{collection: string, field: string, ref: ValueRef, baseline: mixed}> $strippedRefs
	 * @return array<string, mixed>
	 */
	private function stripNoOpUpdates(
		string $collectionName,
		array $baselineValues,
		array $mergedValues,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
		array &$strippedRefs,
	): array {
		foreach ($mergedValues as $field => $value) {
			if ($value instanceof ValueRef) {
				$srcRecord = $value->getRecord();
				if ($srcRecord->isNew()) {
					continue;
				}

				$srcHash = $srcRecord->getStateHash();
				$srcField = $value->getField();
				$srcFieldMutated = array_key_exists($srcField, $plannedValuesByHash[$srcHash] ?? [])
					&& ($srcRecord->getOriginalValues()[$srcField] ?? null) !== $plannedValuesByHash[$srcHash][$srcField];

				if (! $srcFieldMutated && isset($activeUpdateHashes[$srcHash])) {
					$fieldDef = $srcRecord->getCollection()->getField($srcField);
					if ($fieldDef !== null && $fieldDef->isGeneratedWhen(When::UPDATE)) {
						$srcFieldMutated = true;
					}
				}

				if ($srcFieldMutated) {
					continue;
				}
			}

			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);
			if (! $known || ! array_key_exists($field, $baselineValues)) {
				continue;
			}

			$baselineValue = $baselineValues[$field];
			[$knownBaseline, $concreteBaseline] = $this->resolveKnownValue($baselineValue, $plannedValuesByHash, $activeUpdateHashes);
			if ($knownBaseline && $concreteBaseline === $concrete) {
				if ($value instanceof ValueRef && ! ($baselineValue instanceof ValueRef && $baselineValue->equals($value))) {
					$strippedRefs[] = [
						'collection' => $collectionName,
						'field' => (string) $field,
						'ref' => $value,
						'baseline' => $baselineValue instanceof ValueRef ? $baselineValue : $concreteBaseline,
					];
				}
				unset($mergedValues[$field]);
			}
		}

		return $mergedValues;
	}

	/**
	 * @param list<array{field: string, value: mixed}> $rawAgreements
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @param array<string, true> $activeDeletesByHash
	 * @return list<array{field: string, value: mixed}>
	 */
	private function resolveValueAgreements(
		RowEffect $write,
		array $rawAgreements,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
		array $activeDeletesByHash,
	): array {
		$deferred = [];

		foreach ($rawAgreements as $agreement) {
			$field = $agreement['field'];
			$agreedValue = $agreement['value'];

			if (
				$agreedValue instanceof ValueRef
				&& ! $write->removesRecord
				&& ($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update)
				&& ($agreedValue->getRecord()->isRemoved() || isset($activeDeletesByHash[$agreedValue->getRecord()->getStateHash()]))
			) {
				$deferred[] = $agreement;

				continue;
			}

			$primaryValue = match (true) {
				array_key_exists($field, $write->values) => $write->values[$field],
				array_key_exists($field, $write->uniqueIdentity) => $write->uniqueIdentity[$field],
				$write->record !== null && array_key_exists($field, $plannedValuesByHash[$write->record->getStateHash()] ?? []) => $plannedValuesByHash[$write->record->getStateHash()][$field],
				$write->record !== null && $write->record->hasValue($field) => $write->record->getValue($field),
				default => null,
			};

			[$knownPrimary, $concretePrimary] = $this->resolveKnownValue($primaryValue, $plannedValuesByHash, $activeUpdateHashes);
			[$knownAgreed, $concreteAgreed] = $this->resolveKnownValue($agreedValue, $plannedValuesByHash, $activeUpdateHashes);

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
	 * @param array<string, true> $activeUpdateHashes
	 * @param array<string, true> $visiting
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolveKnownValue(
		mixed $value,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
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

		if (isset($activeUpdateHashes[$hash])) {
			$fieldDef = $source->getCollection()->getField($field);
			if ($fieldDef !== null && $fieldDef->isGeneratedWhen(When::UPDATE)) {
				return [false, $value];
			}
		}

		$sourceValues = $plannedValuesByHash[$hash] ?? $source->getValues();
		if (! array_key_exists($field, $sourceValues) || $sourceValues[$field] === null) {
			return [false, $value];
		}

		$candidate = $sourceValues[$field];
		if ($candidate instanceof ValueRef) {
			return $this->resolveKnownValue($candidate, $plannedValuesByHash, $activeUpdateHashes, $visiting);
		}

		return [true, $candidate];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 */
	private function canonicalUniqueSignature(
		CollectionInterface $collection,
		array $fields,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
	): string {
		ksort($fields);
		$tokens = [];

		foreach ($fields as $field => $value) {
			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);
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
