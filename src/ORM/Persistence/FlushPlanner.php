<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use BackedEnum;
use Closure;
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
 * Linear write planner: generates independent contributions from a ChangeSet into a
 * mutable FlushPlan, runs behavior/transformer hooks, applies a single post-transform
 * consolidation policy (respecting transitive ordering and condition compatibility),
 * orders dependencies, enforces integrity invariants, and seals FlushPlan.
 */
final class FlushPlanner
{
	/**
	 * @param (Closure(FlushPlan): void)|null $transformPhase Internal hook for operation scopes and behaviors.
	 * @param (Closure(FlushPlan): void)|null $afterTransform Internal hook run after user transformer, before consolidation.
	 */
	public function plan(
		ChangeSet $changeSet,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $transformPhase = null,
		?Closure $afterTransform = null,
	): FlushPlan {
		$plan = new FlushPlan($changeSet);
		$orderIndex = 0;
		$keylessRemovals = [];
		$noOpCleanRecords = [];
		/** @var array<string, int> $newInsertIdByHash */
		$newInsertIdByHash = [];

		// 1. Generate record contributions.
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
			foreach ($this->planRecord($record, $origin) as $effect) {
				$id = $plan->addInitial($effect, $orderIndex++, fromRelation: false, fromNewRecordInsert: $record->isNew());
				if ($record->isNew() && $effect->operation === RowEffectOperation::Insert) {
					$newInsertIdByHash[$record->getStateHash()] = $id;
				}
			}
		}

		// 2. Generate relation contributions (folding FK updates onto NEW record inserts so
		//    behaviors and scopes observe the complete insert payload).
		foreach ($changeSet->getRelationChanges() as $relationChange) {
			$relation = RelationPersistencePlanner::resolveRelation($relationChange);
			$planner = RelationPersistencePlanner::resolvePlanner($relation);
			$origin = $this->relationOrigin($relationChange);
			$ownerHash = $relationChange->getOwner()->getStateHash();

			foreach ($planner->plan($relation, $relationChange) as $effect) {
				if ($effect->target->isRecord() && $effect->record !== null && $changeSet->getRecord($effect->record->getStateHash()) !== $effect->record) {
					throw new RelationPersistenceException(sprintf(
						"Relation '%s' target RecordState is not managed by the session.",
						$relation->getName(),
					));
				}

				$effect = $this->tagContribution($effect, $origin, $ownerHash);

				if (
					$effect->operation === RowEffectOperation::Update
					&& $effect->record !== null
					&& isset($newInsertIdByHash[$effect->record->getStateHash()])
				) {
					$insertId = $newInsertIdByHash[$effect->record->getStateHash()];
					$this->foldIntoNewInsert($plan, $insertId, $effect, $origin);
					continue;
				}

				$plan->addInitial($effect, $orderIndex++, fromRelation: true, fromNewRecordInsert: false);
			}
		}

		if ($plan->isEmpty() && $transformPhase === null && $transformer === null) {
			return FlushPlan::sealed($changeSet, [], $keylessRemovals, $noOpCleanRecords);
		}

		// 3. Transform phase: operation hooks, scopes, write hooks, external transformer.
		$transformPhase?->__invoke($plan);
		$transformer?->transform($plan);
		$afterTransform?->__invoke($plan);

		$suppressedHashes = $plan->getSuppressedRecordHashes();

		if ($plan->isEmpty()) {
			$plan->seal([], $keylessRemovals, $this->filterNoOpCleanRecords($noOpCleanRecords, $suppressedHashes, []), array_keys($suppressedHashes));

			return $plan;
		}

		// 4. Single post-transform consolidation pass.
		[$nodes, $nodeOrder, $plannedValuesByHash, $activeUpdateHashes, $activeDeletesByHash, $postNoOps] = $this->consolidate(
			$changeSet,
			$plan->getEntries(),
			$keylessRemovals,
			$suppressedHashes,
		);
		array_push($noOpCleanRecords, ...$postNoOps);

		if ($nodes === []) {
			$plan->seal([], $keylessRemovals, $this->filterNoOpCleanRecords($noOpCleanRecords, $suppressedHashes, []), array_keys($suppressedHashes));

			return $plan;
		}

		// 5. Validate targets, resolve value agreements, order topologically, enforce integrity, seal.
		/** @var array<string, list<int>> $recordWriteIds */
		$recordWriteIds = [];
		/** @var array<string, list<int>> $uniqueWriteIds */
		$uniqueWriteIds = [];
		/** @var array<string, true> $activeRecordHashes */
		$activeRecordHashes = [];
		/** @var array<string, true> $insertedRecordHashes */
		$insertedRecordHashes = [];

		foreach ($nodes as $write) {
			if ($write->record !== null && $write->operation === RowEffectOperation::Insert) {
				$hash = $write->record->getStateHash();
				if (isset($insertedRecordHashes[$hash])) {
					throw new StateException(sprintf(
						"Flush plan contains duplicate inserts targeting record '%s' in collection '%s'.",
						$hash,
						$write->collection->getName(),
					));
				}
				$insertedRecordHashes[$hash] = true;
			}
		}

		foreach ($nodes as $id => $write) {
			if (! ($write->record !== null && $write->record->isNew() && isset($insertedRecordHashes[$write->record->getStateHash()]))) {
				$write->assertExecutableTarget();
			}

			if ($write->record !== null) {
				$hash = $write->record->getStateHash();
				$activeRecordHashes[$hash] = true;
				$recordWriteIds[$hash][] = $id;
			} elseif ($write->uniqueIdentity !== []) {
				$signature = $this->canonicalUniqueSignature($write->collection, $write->uniqueIdentity, $plannedValuesByHash, $activeUpdateHashes);
				if (isset($uniqueWriteIds[$signature])) {
					throw new StateException(sprintf("Flush plan contains duplicate writes targeting unique row '%s'.", $signature));
				}
				$uniqueWriteIds[$signature] = [$id];
			}

			$deferred = $this->resolveValueAgreements($write, $write->valueAgreements, $plannedValuesByHash, $activeUpdateHashes, $activeDeletesByHash);
			if ($deferred !== $write->valueAgreements) {
				$nodes[$id] = $write->withValueAgreements($deferred);
			}
		}

		$resolveTargetIds = function (RowTarget|int $target) use ($nodes, $recordWriteIds, $uniqueWriteIds, $plannedValuesByHash, $activeUpdateHashes): array {
			if (is_int($target)) {
				return isset($nodes[$target]) ? [$target] : [];
			}
			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);

				return $recordWriteIds[$record->getStateHash()] ?? [];
			}
			if ($target->isAnonymous()) {
				return [];
			}

			$signature = $this->canonicalUniqueSignature($target->getCollection(), $target->getFields(), $plannedValuesByHash, $activeUpdateHashes);

			return $uniqueWriteIds[$signature] ?? [];
		};

		$orderedWrites = [];
		foreach ((new FlushWriteOrderer())->order($nodes, $nodeOrder, $resolveTargetIds) as $id) {
			$orderedWrites[] = $nodes[$id];
		}

		$this->assertIntegrity($changeSet, $orderedWrites, $keylessRemovals, $suppressedHashes);

		$plan->seal(
			$orderedWrites,
			$keylessRemovals,
			$this->filterNoOpCleanRecords($noOpCleanRecords, $suppressedHashes, $activeRecordHashes),
			array_keys($suppressedHashes),
		);

		return $plan;
	}

	/**
	 * @return iterable<RowEffect>
	 */
	private function planRecord(RecordSnapshot $record, string $origin): iterable
	{
		if ($record->isNew()) {
			yield RowEffect::insert($record, $record->getValues(), origin: $origin);

			return;
		}
		if ($record->isDirty()) {
			$dirty = $record->getDirtyValues();
			if ($dirty !== []) {
				yield RowEffect::update($record, $dirty, origin: $origin);
			}

			return;
		}
		if ($record->isRemoved() && $record->hasKey()) {
			yield RowEffect::delete($record, origin: $origin);
		}
	}

	private function tagContribution(RowEffect $effect, string $origin, ?string $relationOwnerHash): RowEffect
	{
		$origins = $effect->origins !== [] ? $effect->origins : [$origin];
		$fieldOrigins = $effect->fieldOrigins;
		foreach (array_keys($effect->values) as $field) {
			$fieldOrigins[(string) $field] ??= $origin;
		}

		return new RowEffect(
			$effect->operation,
			$effect->target,
			$effect->values,
			$effect->conditions,
			$effect->expectedAffectedRows,
			$effect->getFieldSource(),
			$effect->after,
			$effect->before,
			$effect->valueAgreements,
			$origins,
			$fieldOrigins,
			$effect->removesRecord,
			$relationOwnerHash ?? $effect->relationOwnerHash,
		);
	}

	private function foldIntoNewInsert(FlushPlan $plan, int $insertId, RowEffect $fkUpdate, string $origin): void
	{
		$insert = $plan->get($insertId);
		$values = $insert->values;
		$fieldOrigins = $insert->fieldOrigins;
		$agreements = [...$insert->valueAgreements, ...$fkUpdate->valueAgreements];

		foreach ($fkUpdate->values as $field => $value) {
			$key = (string) $field;
			if (! array_key_exists($key, $values) || $values[$key] === null) {
				$values[$key] = $value;
				$fieldOrigins[$key] = $fkUpdate->fieldOrigins[$key] ?? $origin;
				continue;
			}
			$existing = $values[$key];
			if ($existing instanceof ValueRef && $value instanceof ValueRef && $existing->equals($value)) {
				continue;
			}
			if ($existing === $value) {
				continue;
			}
			if ($existing instanceof ValueRef || $value instanceof ValueRef) {
				$agreements[] = ['field' => $key, 'value' => $value];
				continue;
			}
			throw new StateException(sprintf(
				"Conflicting writes to '%s.%s' on row '%s' between %s and %s.",
				$insert->collection->getName(),
				$key,
				$insert->record?->getStateHash() ?? '',
				$fieldOrigins[$key] ?? ($insert->origins[0] ?? 'record'),
				$origin,
			));
		}

		$merged = new RowEffect(
			RowEffectOperation::Insert,
			$insert->target,
			$values,
			[],
			$insert->expectedAffectedRows->intersect($fkUpdate->expectedAffectedRows) ?? $insert->expectedAffectedRows,
			$insert->getFieldSource(),
			[...$insert->after, ...$fkUpdate->after],
			[...$insert->before, ...$fkUpdate->before],
			$agreements,
			array_values(array_unique([...$insert->origins, ...$fkUpdate->origins])),
			$fieldOrigins,
			false,
			$insert->relationOwnerHash ?? $fkUpdate->relationOwnerHash,
		);

		$plan->replaceInitial($insertId, $merged, markFromRelation: true);
	}

	/**
	 * Single consolidation pass: merges compatible unordered contributions on the same
	 * target while preserving independent identity for transitively ordered writes and
	 * stripping no-op updates once.
	 *
	 * @param array<int, array{
	 *   id: int,
	 *   write: RowEffect,
	 *   order: int,
	 *   fromRelation: bool,
	 *   fromNewRecordInsert: bool,
	 *   originalWriteKeys: list<string>,
	 * }> $entries
	 * @param list<string> $keylessRemovals
	 * @param array<string, true> $suppressedHashes
	 * @return array{
	 *   0: array<int, RowEffect>,
	 *   1: array<int, int>,
	 *   2: array<string, array<string, mixed>>,
	 *   3: array<string, true>,
	 *   4: array<string, true>,
	 *   5: list<string>,
	 * }
	 */
	private function consolidate(
		ChangeSet $changeSet,
		array $entries,
		array $keylessRemovals,
		array $suppressedHashes,
	): array {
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
		$activeDeletesByHash = array_fill_keys($keylessRemovals, true);
		/** @var array<string, list<int>> $idsByRecord */
		$idsByRecord = [];
		/** @var array<string, list<int>> $idsByUnique */
		$idsByUnique = [];

		foreach ($entries as $id => $entry) {
			$write = $entry['write'];
			if ($write->record !== null) {
				$hash = $write->record->getStateHash();
				$idsByRecord[$hash][] = $id;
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
		}

		/** @var array<string, list<array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool}>> $byTarget */
		$byTarget = [];
		/** @var array<string, array<string, mixed>> $uniqueByTarget */
		$uniqueByTarget = [];
		/** @var array<int, RowEffect> $nodes */
		$nodes = [];
		/** @var array<int, int> $nodeOrder */
		$nodeOrder = [];

		foreach ($entries as $id => $entry) {
			$write = $entry['write'];
			if ($write->target->isAnonymous()) {
				$nodes[$id] = $write;
				$nodeOrder[$id] = $entry['order'];
				continue;
			}
			if ($write->record !== null) {
				$key = 'r:' . $write->record->getStateHash();
			} else {
				$key = $this->canonicalUniqueSignature($write->collection, $write->uniqueIdentity, $plannedValuesByHash, $activeUpdateHashes);
				$uniqueByTarget[$key] ??= $write->uniqueIdentity;
				$idsByUnique[$key][] = $id;
			}
			$byTarget[$key][] = $entry;
		}

		// Build explicit ordering graph (direct + transitive) so ordered writes (e.g. A -> B -> C) stay distinct.
		$orderEdges = $this->buildOrderEdges($entries, $idsByRecord, $idsByUnique, $plannedValuesByHash, $activeUpdateHashes);

		/** @var array<int, int> $idRemap */
		$idRemap = [];
		$noOpRecords = [];

		foreach ($byTarget as $targetKey => $groupEntries) {
			$snapshot = str_starts_with($targetKey, 'r:') ? $changeSet->getRecord(substr($targetKey, 2)) : null;
			$uniqueIdentity = $uniqueByTarget[$targetKey] ?? [];
			$clusters = $this->partitionClusters($groupEntries, $orderEdges);

			foreach ($clusters as $cluster) {
				$merged = $this->mergeCluster(
					$targetKey,
					$cluster[0]['write']->collection,
					$snapshot,
					$uniqueIdentity,
					$cluster,
					$plannedValuesByHash,
					$activeUpdateHashes,
					$activeDeletesByHash,
				);

				if ($merged === null) {
					if ($snapshot !== null && $snapshot->isDirty()) {
						$noOpRecords[] = $snapshot->getStateHash();
					}
					continue;
				}

				[$mergedWrite, $minOrder] = $merged;
				$survivingId = $cluster[0]['id'];
				$nodes[$survivingId] = $mergedWrite;
				$nodeOrder[$survivingId] = $minOrder;

				foreach ($cluster as $member) {
					if ($member['id'] !== $survivingId) {
						$idRemap[$member['id']] = $survivingId;
					}
				}
			}
		}

		if ($idRemap !== []) {
			foreach ($nodes as $id => $write) {
				$before = $this->remapOrderTargets($write->before, $idRemap, $id);
				$after = $this->remapOrderTargets($write->after, $idRemap, $id);
				if ($before !== $write->before || $after !== $write->after) {
					$nodes[$id] = new RowEffect(
						$write->operation,
						$write->target,
						$write->values,
						$write->conditions,
						$write->expectedAffectedRows,
						$write->getFieldSource(),
						$after,
						$before,
						$write->valueAgreements,
						$write->origins,
						$write->fieldOrigins,
						$write->removesRecord,
						$write->relationOwnerHash,
					);
				}
			}
		}

		return [$nodes, $nodeOrder, $plannedValuesByHash, $activeUpdateHashes, $activeDeletesByHash, $noOpRecords];
	}

	/**
	 * @param array<int, array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool, originalWriteKeys: list<string>}> $entries
	 * @param array<string, list<int>> $idsByRecord
	 * @param array<string, list<int>> $idsByUnique
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @return array<int, array<int, true>>
	 */
	private function buildOrderEdges(
		array $entries,
		array $idsByRecord,
		array $idsByUnique,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
	): array {
		$resolve = function (RowTarget|int $target) use ($entries, $idsByRecord, $idsByUnique, $plannedValuesByHash, $activeUpdateHashes): array {
			if (is_int($target)) {
				return isset($entries[$target]) ? [$target] : [];
			}
			if ($target->isRecord()) {
				$record = $target->getRecord();
				assert($record instanceof RecordSnapshot);

				return $idsByRecord[$record->getStateHash()] ?? [];
			}
			if ($target->isAnonymous()) {
				return [];
			}

			return $idsByUnique[$this->canonicalUniqueSignature($target->getCollection(), $target->getFields(), $plannedValuesByHash, $activeUpdateHashes)] ?? [];
		};

		/** @var array<int, array<int, true>> $edges */
		$edges = [];
		foreach ($entries as $id => $entry) {
			foreach ($entry['write']->after as $dep) {
				foreach ($resolve($dep) as $depId) {
					if ($depId !== $id) {
						$edges[$depId][$id] = true;
					}
				}
			}
			foreach ($entry['write']->before as $next) {
				foreach ($resolve($next) as $nextId) {
					if ($nextId !== $id) {
						$edges[$id][$nextId] = true;
					}
				}
			}
		}

		return $edges;
	}

	/**
	 * @param list<array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool}> $entries
	 * @param array<int, array<int, true>> $orderEdges
	 * @return list<list<array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool}>>
	 */
	private function partitionClusters(array $entries, array $orderEdges): array
	{
		if (count($entries) <= 1) {
			return [$entries];
		}

		$clusters = [];
		foreach ($entries as $candidate) {
			$placed = false;
			foreach ($clusters as &$cluster) {
				if ($this->canJoinCluster($candidate, $cluster, $orderEdges)) {
					$cluster[] = $candidate;
					$placed = true;
					break;
				}
			}
			unset($cluster);
			if (! $placed) {
				$clusters[] = [$candidate];
			}
		}

		return $clusters;
	}

	/**
	 * @param array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool} $candidate
	 * @param list<array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool}> $cluster
	 * @param array<int, array<int, true>> $orderEdges
	 */
	private function canJoinCluster(array $candidate, array $cluster, array $orderEdges): bool
	{
		$cWrite = $candidate['write'];
		foreach ($cluster as $member) {
			if ($this->canReach($candidate['id'], $member['id'], $orderEdges) || $this->canReach($member['id'], $candidate['id'], $orderEdges)) {
				return false;
			}
			$mWrite = $member['write'];
			// Keep distinct post-insert updates on a new record separate from its insert;
			// duplicate inserts are rejected explicitly after consolidation.
			if (
				($cWrite->operation === RowEffectOperation::Insert && $mWrite->operation === RowEffectOperation::Update && $mWrite->record?->isNew())
				|| ($mWrite->operation === RowEffectOperation::Insert && $cWrite->operation === RowEffectOperation::Update && $cWrite->record?->isNew())
				|| ($cWrite->operation === RowEffectOperation::Insert && $mWrite->operation === RowEffectOperation::Insert && ($cWrite->record !== null || ! $candidate['fromRelation'] || ! $member['fromRelation']))
			) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param array<int, array<int, true>> $edges
	 */
	private function canReach(int $start, int $target, array $edges): bool
	{
		if ($start === $target || ! isset($edges[$start])) {
			return false;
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
	 * @param list<array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool}> $cluster
	 * @param array<string, mixed> $uniqueIdentity
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @param array<string, true> $activeDeletesByHash
	 * @return array{0: RowEffect, 1: int}|null
	 */
	private function mergeCluster(
		string $bucketKey,
		CollectionInterface $collection,
		?RecordSnapshot $snapshot,
		array $uniqueIdentity,
		array $cluster,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
		array $activeDeletesByHash,
	): ?array {
		$inserts = $updates = $deletes = [];
		foreach ($cluster as $item) {
			match ($item['write']->operation) {
				RowEffectOperation::Insert => $inserts[] = $item,
				RowEffectOperation::Update => $updates[] = $item,
				RowEffectOperation::Delete => $deletes[] = $item,
			};
		}

		$rowLabel = $snapshot !== null ? ($snapshot->getKey()?->getDebugString() ?? $snapshot->getStateHash()) : $bucketKey;
		$originOf = static fn (array $item): string => $item['write']->origins[0] ?? 'transform';

		if ($inserts !== [] && $deletes !== []) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s' row '%s': insert from %s conflicts with delete from %s.",
				$collection->getName(),
				$rowLabel,
				$originOf($inserts[0]),
				$originOf($deletes[0]),
			));
		}

		if ($inserts !== [] && $updates !== [] && ($snapshot === null || ! $snapshot->isNew())) {
			throw new StateException(sprintf(
				"Conflicting writes on collection '%s' row '%s': insert from %s conflicts with update from %s.",
				$collection->getName(),
				$rowLabel,
				$originOf($inserts[0]),
				$originOf($updates[0]),
			));
		}

		if ($deletes !== [] && $updates !== []) {
			foreach ($updates as $updateItem) {
				$this->assertNoOpAgainstDeletion($collection, $snapshot, $updateItem['write'], $originOf($deletes[0]), $originOf($updateItem), $plannedValuesByHash, $activeUpdateHashes);
			}
		} elseif ($snapshot !== null && $snapshot->isRemoved() && $updates !== [] && ! $updates[0]['write']->removesRecord) {
			foreach ($updates as $updateItem) {
				$this->assertNoOpAgainstDeletion($collection, $snapshot, $updateItem['write'], $this->recordOrigin($snapshot), $originOf($updateItem), $plannedValuesByHash, $activeUpdateHashes);
			}

			return null;
		}

		$operation = match (true) {
			$deletes !== [] => RowEffectOperation::Delete,
			$inserts !== [] => RowEffectOperation::Insert,
			default => RowEffectOperation::Update,
		};

		$first = $cluster[0]['write'];
		$expected = $first->expectedAffectedRows;
		$origins = $first->origins !== [] ? $first->origins : ['transform'];
		$relationOwnerHash = $first->relationOwnerHash;
		$minOrder = $cluster[0]['order'];
		$removesRecord = $first->removesRecord;

		foreach (array_slice($cluster, 1) as $item) {
			$w = $item['write'];
			array_push($origins, ...($w->origins !== [] ? $w->origins : ['transform']));
			$relationOwnerHash ??= $w->relationOwnerHash;
			$minOrder = min($minOrder, $item['order']);
			$removesRecord = $removesRecord || $w->removesRecord;
			$mergedExpected = $expected->intersect($w->expectedAffectedRows);
			if ($mergedExpected === null) {
				throw new StateException(sprintf(
					"Conflicting expected affected-row counts on collection '%s' row '%s' between %s (%s) and %s (%s).",
					$collection->getName(),
					$rowLabel,
					$originOf($cluster[0]),
					$expected->describe(),
					$originOf($item),
					$w->expectedAffectedRows->describe(),
				));
			}
			$expected = $mergedExpected;
		}

		if ($expected->accepts(0) && count($cluster) > 1) {
			$firstConditions = $first->conditions;
			foreach (array_slice($cluster, 1) as $other) {
				if ($firstConditions !== $other['write']->conditions) {
					throw new StateException(sprintf(
						"Conflicting conditional writes on collection '%s' row '%s': cannot merge independently guarded optional effects from %s and %s.",
						$collection->getName(),
						$rowLabel,
						$originOf($cluster[0]),
						$originOf($other),
					));
				}
			}
		}

		$conditions = $rawAgreements = $before = $after = [];
		$fieldSource = null;
		foreach ($cluster as $item) {
			$w = $item['write'];
			if ($fieldSource === null && $w->conditions !== []) {
				$fieldSource = $w->getFieldSource();
			}
			foreach ($w->conditions as $c) {
				if (! in_array($c, $conditions, true)) {
					$conditions[] = $c;
				}
			}
			array_push($rawAgreements, ...$w->valueAgreements);
			foreach ($w->before as $t) {
				if (! in_array($t, $before, true)) {
					$before[] = $t;
				}
			}
			foreach ($w->after as $t) {
				if (! in_array($t, $after, true)) {
					$after[] = $t;
				}
			}
		}
		$fieldSource ??= $first->getFieldSource();

		$mergedValues = $fieldOrigins = [];
		if ($operation !== RowEffectOperation::Delete) {
			[$mergedValues, $fieldOrigins] = $this->mergeValues($collection, $rowLabel, $cluster, $plannedValuesByHash, $activeUpdateHashes, $rawAgreements);
		}

		if ($operation === RowEffectOperation::Update) {
			if ($snapshot !== null && ! $snapshot->hasKey() && ! $snapshot->isNew()) {
				throw new InvalidCommandException(sprintf("Dirty record for collection '%s' cannot be planned without a key.", $collection->getName()));
			}
			if (! $removesRecord && ! ($snapshot !== null && $snapshot->isNew())) {
				$baselineValues = $snapshot !== null
					? ($snapshot->getOriginalValues() + ($snapshot->getKey()?->getValues() ?? []))
					: $uniqueIdentity;
				$mergedValues = $this->stripNoOpUpdates($baselineValues, $mergedValues, $plannedValuesByHash, $activeUpdateHashes, $activeDeletesByHash);
				if ($mergedValues === []) {
					return null;
				}
				$fieldOrigins = array_intersect_key($fieldOrigins, $mergedValues);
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
				$operation === RowEffectOperation::Insert ? [] : $conditions,
				$expected,
				$fieldSource,
				$after,
				$before,
				$rawAgreements,
				array_values(array_unique($origins)),
				$fieldOrigins,
				$operation === RowEffectOperation::Insert ? false : $removesRecord,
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
	 * @param list<array{id: int, write: RowEffect, order: int, fromRelation: bool, fromNewRecordInsert: bool}> $items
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
		$merged = $fieldOrigins = $placeholders = [];

		foreach ($items as $item) {
			$effect = $item['write'];
			if ($effect->operation === RowEffectOperation::Delete) {
				continue;
			}
			$defaultOrigin = $effect->origins[0] ?? 'transform';

			foreach ($effect->values as $field => $value) {
				$fieldKey = (string) $field;
				$origin = $effect->fieldOrigins[$fieldKey] ?? $defaultOrigin;

				if (! array_key_exists($fieldKey, $merged)) {
					$merged[$fieldKey] = $value;
					$fieldOrigins[$fieldKey] = $origin;
					$placeholders[$fieldKey] = $item['fromNewRecordInsert'] && $value === null;
					continue;
				}
				if ($placeholders[$fieldKey] === true) {
					$merged[$fieldKey] = $value;
					if ($value !== null) {
						$fieldOrigins[$fieldKey] = $origin;
						$placeholders[$fieldKey] = false;
					}
					continue;
				}
				if ($item['fromNewRecordInsert'] && $value === null) {
					continue;
				}

				$existing = $merged[$fieldKey];
				if ($existing instanceof ValueRef && $value instanceof ValueRef && $existing->equals($value)) {
					continue;
				}

				[$knownExisting, $concreteExisting] = $this->resolveKnownValue($existing, $plannedValuesByHash, $activeUpdateHashes);
				[$knownNext, $concreteNext] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);

				if ($knownExisting && $knownNext && $concreteExisting === $concreteNext) {
					if ($existing instanceof ValueRef || $value instanceof ValueRef) {
						$rawAgreements[] = ['field' => $fieldKey, 'value' => $value];
					}
					continue;
				}

				throw new StateException(sprintf(
					"Conflicting writes to '%s.%s' on row '%s' between %s and %s.",
					$collection->getName(),
					$fieldKey,
					$rowLabel,
					$fieldOrigins[$fieldKey],
					$origin,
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
	 * @param array<string, true> $activeDeletesByHash
	 * @return array<string, mixed>
	 */
	private function stripNoOpUpdates(
		array $baselineValues,
		array $mergedValues,
		array $plannedValuesByHash,
		array $activeUpdateHashes,
		array $activeDeletesByHash,
	): array {
		foreach ($mergedValues as $field => $value) {
			if ($value instanceof ValueRef) {
				$srcRecord = $value->getRecord();
				$srcHash = $srcRecord->getStateHash();
				if ($srcRecord->isNew() || $srcRecord->isRemoved() || isset($activeDeletesByHash[$srcHash])) {
					continue;
				}

				$srcField = $value->getField();
				$srcMutated = array_key_exists($srcField, $plannedValuesByHash[$srcHash] ?? [])
					&& ($srcRecord->getOriginalValues()[$srcField] ?? null) !== $plannedValuesByHash[$srcHash][$srcField];
				if (! $srcMutated && isset($activeUpdateHashes[$srcHash])) {
					$fieldDef = $srcRecord->getCollection()->getField($srcField);
					$srcMutated = $fieldDef !== null && $fieldDef->isGeneratedWhen(When::UPDATE);
				}
				if ($srcMutated) {
					continue;
				}
			}

			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);
			if (! $known || ! array_key_exists($field, $baselineValues)) {
				continue;
			}
			[$knownBase, $concreteBase] = $this->resolveKnownValue($baselineValues[$field], $plannedValuesByHash, $activeUpdateHashes);
			if ($knownBase && $concreteBase === $concrete) {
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
	 * @param list<RowEffect> $writes
	 * @param list<string> $keylessRemovals
	 * @param array<string, true> $suppressedHashes
	 */
	private function assertIntegrity(ChangeSet $changeSet, array $writes, array $keylessRemovals, array $suppressedHashes): void
	{
		/** @var array<string, true> $deletedHashes */
		$deletedHashes = array_fill_keys($keylessRemovals, true);
		/** @var array<string, list<RowEffect>> $activeWritesByHash */
		$activeWritesByHash = [];

		foreach ($writes as $write) {
			if ($write->record !== null) {
				$hash = $write->record->getStateHash();
				$activeWritesByHash[$hash][] = $write;
				if ($write->operation === RowEffectOperation::Delete || $write->removesRecord) {
					$deletedHashes[$hash] = true;
				}
			}
			if ($write->operation === RowEffectOperation::Update && $write->collection->hasPrimaryKey()) {
				foreach ($write->collection->getPrimaryKey() as $pkField) {
					if (array_key_exists($pkField, $write->values)) {
						throw new StateException(sprintf(
							"Cannot edit primary key field '%s.%s' on existing record via %s.",
							$write->collection->getName(),
							$pkField,
							$write->fieldOrigins[$pkField] ?? implode(', ', $write->origins),
						));
					}
				}
			}
		}

		foreach ($writes as $write) {
			$checkDelete = ! $write->removesRecord && ($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update);
			foreach ([$write->values, $write->uniqueIdentity] as $map) {
				foreach ($map as $field => $value) {
					if ($value instanceof ValueRef) {
						$this->assertValueRefIntegrity($write->collection, (string) $field, $value, $changeSet, $activeWritesByHash, $deletedHashes, $suppressedHashes, $checkDelete);
					}
				}
			}
			foreach ($write->valueAgreements as $agreement) {
				if ($agreement['value'] instanceof ValueRef) {
					$this->assertValueRefIntegrity($write->collection, $agreement['field'], $agreement['value'], $changeSet, $activeWritesByHash, $deletedHashes, $suppressedHashes, $checkDelete);
				}
			}
		}
	}

	/**
	 * @param array<string, list<RowEffect>> $activeWritesByHash
	 * @param array<string, true> $deletedHashes
	 * @param array<string, true> $suppressedHashes
	 */
	private function assertValueRefIntegrity(
		CollectionInterface $targetCollection,
		string $targetField,
		ValueRef $ref,
		ChangeSet $changeSet,
		array $activeWritesByHash,
		array $deletedHashes,
		array $suppressedHashes,
		bool $checkDelete,
	): void {
		$source = $ref->getRecord();
		$sourceHash = $source->getStateHash();
		$sourceField = $ref->getField();

		if ($checkDelete && ($source->isRemoved() || isset($deletedHashes[$sourceHash]))) {
			throw new StateException(sprintf(
				"Conflicting relation writes: record '%s' in collection '%s' is marked for deletion while another relation writes to it.",
				$sourceHash,
				$source->getCollection()->getName(),
			));
		}
		if ($changeSet->getRecord($sourceHash) !== $source) {
			throw new StateException(sprintf(
				"Cannot plan write to '%s.%s': referenced record '%s' in collection '%s' is not managed by the ChangeSet.",
				$targetCollection->getName(),
				$targetField,
				$sourceHash,
				$source->getCollection()->getName(),
			));
		}

		$sourceWrites = $activeWritesByHash[$sourceHash] ?? [];
		if ($source->isNew()) {
			foreach ($sourceWrites as $w) {
				if ($w->operation === RowEffectOperation::Insert) {
					return;
				}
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
		foreach ($sourceWrites as $w) {
			if (array_key_exists($sourceField, $w->values)) {
				return;
			}
			$fieldDef = $w->collection->getField($sourceField);
			$when = match ($w->operation) {
				RowEffectOperation::Insert => When::INSERT,
				RowEffectOperation::Update => When::UPDATE,
				RowEffectOperation::Delete => 0,
			};
			if ($when !== 0 && $fieldDef !== null && $fieldDef->isGeneratedWhen($when)) {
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
	 * @param list<RowTarget|int> $targets
	 * @param array<int, int> $idRemap
	 * @return list<RowTarget|int>
	 */
	private function remapOrderTargets(array $targets, array $idRemap, int $selfId): array
	{
		$remapped = [];
		foreach ($targets as $target) {
			if (is_int($target) && isset($idRemap[$target])) {
				$target = $idRemap[$target];
			}
			if ($target !== $selfId && ! in_array($target, $remapped, true)) {
				$remapped[] = $target;
			}
		}

		return $remapped;
	}

	/**
	 * @param list<string> $noOpCleanRecords
	 * @param array<string, true> $suppressedHashes
	 * @param array<string, true> $activeRecordHashes
	 * @return list<string>
	 */
	private function filterNoOpCleanRecords(array $noOpCleanRecords, array $suppressedHashes, array $activeRecordHashes): array
	{
		return array_values(array_filter(
			array_unique($noOpCleanRecords),
			static fn (string $hash): bool => ! isset($suppressedHashes[$hash]) && ! isset($activeRecordHashes[$hash]),
		));
	}

	/**
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 * @param array<string, true> $visiting
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolveKnownValue(mixed $value, array $plannedValuesByHash, array $activeUpdateHashes, array $visiting = []): array
	{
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

		return $candidate instanceof ValueRef
			? $this->resolveKnownValue($candidate, $plannedValuesByHash, $activeUpdateHashes, $visiting)
			: [true, $candidate];
	}

	/**
	 * @param array<string, mixed> $fields
	 * @param array<string, array<string, mixed>> $plannedValuesByHash
	 * @param array<string, true> $activeUpdateHashes
	 */
	private function canonicalUniqueSignature(CollectionInterface $collection, array $fields, array $plannedValuesByHash, array $activeUpdateHashes): string
	{
		ksort($fields);
		$tokens = [];
		foreach ($fields as $field => $value) {
			[$known, $concrete] = $this->resolveKnownValue($value, $plannedValuesByHash, $activeUpdateHashes);
			$tokens[$field] = $known
				? ['c', $this->canonicalValueToken($concrete)]
				: ($value instanceof ValueRef
					? ['r', $value->getRecord()->getStateHash() . "\0" . $value->getField()]
					: ['c', $this->canonicalValueToken($value)]);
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
		return sprintf("record '%s' (%s)", $record->getCollection()->getName(), $record->getKey()?->getDebugString() ?? $record->getStateHash());
	}

	private function relationOrigin(RelationChange $change): string
	{
		$owner = $change->getOwner();

		return sprintf("relation '%s.%s' (%s)", $owner->getCollection()->getName(), $change->getRelationName(), $owner->getKey()?->getDebugString() ?? $owner->getStateHash());
	}
}
