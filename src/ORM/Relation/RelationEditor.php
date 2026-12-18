<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use Closure;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\SessionCheckpoint;
use ON\Data\ORM\SessionContext;
use Throwable;

/**
 * Fluent editor and diff inspector for one managed owner relation.
 */
final class RelationEditor
{
	/**
	 * @param Closure(object): void $admitIntent
	 */
	public function __construct(
		private readonly SessionContext $context,
		private readonly RecordState $owner,
		private readonly RelationInterface $relation,
		private readonly RelationPersistencePlannerInterface $planner,
		private readonly Closure $admitIntent,
	) {
	}

	/**
	 * @param object|array<array-key, mixed>|int|string $target
	 */
	public function attach(object|array|int|string $target): self
	{
		$this->assertMany('attach');

		$this->editMany([$target], false, static fn (ToManyRelationState $state, array $records) => $state->add($records[0]));

		return $this;
	}

	/**
	 * @param object|array<array-key, mixed>|int|string $target
	 */
	public function detach(object|array|int|string $target): self
	{
		$this->assertMany('detach');

		$this->editMany([$target], true, static fn (ToManyRelationState $state, array $records) => $state->remove($records[0]));

		return $this;
	}

	/**
	 * @param iterable<object|array<array-key, mixed>|int|string> $targets
	 */
	public function replace(iterable $targets): self
	{
		$this->assertMany('replace');

		[, $candidate] = $this->prepareManyCandidate();
		if (! $candidate->isFullyLoaded()) {
			throw new StateException(sprintf(
				"Cannot replace relation '%s' on collection '%s' because it is not fully loaded.",
				$this->relation->getName(),
				$this->owner->getCollection()->getName(),
			));
		}

		$this->editMany($targets, false, static fn (ToManyRelationState $state, array $records) => $state->replace($records));

		return $this;
	}

	/**
	 * @param object|array<array-key, mixed>|int|string|null $target
	 */
	public function set(object|array|int|string|null $target): self
	{
		$this->assertSingle('set');

		$this->withTargets($target === null ? [] : [$target], false, function (array $records, Closure $commitRecords): void {
			[$existing, $candidate] = $this->prepareOneCandidate();
			$record = $records[0] ?? null;
			$candidate->set($record);
			$this->planner->validate($this->relation, $candidate);

			$commitRecords();
			if ($existing === null) {
				$this->context->getRelations()->add($candidate);
			} else {
				$existing->set($record);
			}
		});

		return $this;
	}

	public function clear(): self
	{
		$this->assertSingle('clear');

		return $this->set(null);
	}

	/**
	 * Include a staged write to a tracked member in this owner's operation.
	 * Membership is loaded or set separately, and this method stages no row changes.
	 */
	public function includeWrite(RecordState $target): self
	{
		$this->context->assertNoPendingFlush('include a related write');
		$relations = $this->context->getRelations();
		$state = $relations->get($this->owner, $this->relation->getName());
		$isMember = match (true) {
			$state instanceof ToManyRelationState => $state->contains($target) || $state->hasBaselineItem($target),
			$state instanceof ToOneRelationState => $state->getTarget() === $target || $state->getBaselineTarget() === $target,
			default => false,
		};
		if (! $isMember || $this->context->getRecords()->getByStateHash($target->getStateHash()) !== $target) {
			throw new StateException(sprintf("Cannot include a write to an untracked member of relation '%s'.", $this->relation->getName()));
		}

		$relations->includeWrite($this->owner, $this->relation->getName(), $target);

		return $this;
	}

	public function diff(): RelationDiff
	{
		$state = $this->context->getRelations()->get($this->owner, $this->relation->getName());
		if ($state === null) {
			return RelationDiff::empty();
		}

		if ($state instanceof ToManyRelationState) {
			return new RelationDiff($state->getAdded(), $state->getRemoved());
		}

		if ($state instanceof ToOneRelationState) {
			if (! $state->hasChanges()) {
				return RelationDiff::empty();
			}

			$target = $state->getTarget();
			$baseline = $state->getBaselineTarget();
			$added = $target !== null ? [$target] : [];
			$removed = $state->isBaselineKnown() && $baseline !== null ? [$baseline] : [];

			return new RelationDiff($added, $removed, $target === null);
		}

		return RelationDiff::empty();
	}

	/**
	 * @param iterable<object|array<array-key, mixed>|int|string> $targets
	 * @param Closure(ToManyRelationState, list<RecordState>): void $edit
	 */
	private function editMany(iterable $targets, bool $allowRemoved, Closure $edit): void
	{
		$this->withTargets($targets, $allowRemoved, function (array $records, Closure $commitRecords) use ($edit): void {
			[$existing, $candidate] = $this->prepareManyCandidate();
			$edit($candidate, $records);
			$this->planner->validate($this->relation, $candidate);

			$commitRecords();
			if ($existing === null) {
				$this->context->getRelations()->add($candidate);

				return;
			}

			if ($this->owner->isNew() && ! $existing->isFullyLoaded()) {
				$existing->markFullyLoaded();
			}
			$edit($existing, $records);
		});
	}

	/**
	 * @param iterable<object|array<array-key, mixed>|int|string> $targets
	 * @param Closure(list<RecordState>, Closure(): void): void $edit
	 */
	private function withTargets(iterable $targets, bool $allowRemoved, Closure $edit): void
	{
		$checkpoint = null;
		$pendingRecords = [];
		$pendingKeyMerges = [];
		$commitRecords = function () use (&$pendingRecords, &$pendingKeyMerges): void {
			$this->commitPendingRecords($pendingRecords, $pendingKeyMerges);
			$pendingRecords = [];
			$pendingKeyMerges = [];
		};

		try {
			$records = [];
			foreach ($targets as $target) {
				if (is_object($target) && ! $target instanceof RecordState && ! $target instanceof Key && $this->context->getIntents()->has($target)) {
					// Adoption can mutate the graph and must see any earlier key bindings.
					$checkpoint ??= SessionCheckpoint::capture($this->context);
					$commitRecords();
				}
				$records[] = $this->resolveTarget($target, $allowRemoved, $pendingRecords, $pendingKeyMerges);
			}

			$edit($records, $commitRecords);
		} catch (Throwable $exception) {
			$checkpoint?->restore();

			throw $exception;
		}
	}

	/**
	 * @param object|array<array-key, mixed>|int|string $target
	 * @param array<string, RecordState> $pendingRecords
	 * @param list<array{0: RecordState, 1: array<string, mixed>}> $pendingKeyMerges
	 */
	private function resolveTarget(
		object|array|int|string $target,
		bool $allowRemoved,
		array &$pendingRecords,
		array &$pendingKeyMerges,
	): RecordState {
		if ($target instanceof RecordState) {
			if ($this->context->getRecords()->getByStateHash($target->getStateHash()) !== $target) {
				throw new StateException(sprintf(
					"Target RecordState for relation '%s' is not managed by the session.",
					$this->relation->getName(),
				));
			}
			$this->assertTargetCollection($target);
			if (! $allowRemoved && $target->isRemoved()) {
				throw new StateException(sprintf(
					"Cannot use removed target RecordState for relation '%s'.",
					$this->relation->getName(),
				));
			}

			return $target;
		}

		if ($target instanceof Key || is_array($target) || is_int($target) || is_string($target)) {
			$key = $this->relation->getCollection()->getKey($target);
			$existing = $this->context->getRecords()->get($key);
			if ($existing !== null) {
				if ($allowRemoved) {
					return $existing;
				}

				if ($existing->isRemoved()) {
					throw new StateException(sprintf(
						"Cannot reference target key '%s' for relation '%s' because it is already tracked as removed.",
						$key->getDebugString(),
						$this->relation->getName(),
					));
				}

				$pendingKeyMerges[] = [$existing, $key->getValues()];

				return $existing;
			}

			return $pendingRecords[$key->getHash()] ??= RecordState::clean($key, $key->getValues());
		}

		$intent = $this->context->getIntents()->get($target);
		if ($intent !== null) {
			$intentSchema = $intent->getSchema();
			if ($intentSchema !== null && $intentSchema->getCollectionName() !== $this->relation->getCollection()->getName()) {
				throw new StateException(sprintf(
					"Relation '%s' expects targets from collection '%s', got '%s'.",
					$this->relation->getName(),
					$this->relation->getCollection()->getName(),
					$intentSchema->getCollectionName(),
				));
			}

			($this->admitIntent)($target);
		}

		$tracked = $this->context->getRepresentations()->get($target);
		if (! $tracked instanceof RepresentationState) {
			throw new SyncException(sprintf(
				"Target object for relation '%s' is not tracked. Identify, create, or update it in the session first.",
				$this->relation->getName(),
			));
		}

		$record = $tracked->getRootRecord() ?? $tracked->getSingleRecord();
		if (! $record instanceof RecordState) {
			throw new StateException(sprintf(
				"Tracked target for relation '%s' does not resolve to a single record state.",
				$this->relation->getName(),
			));
		}

		$this->assertTargetCollection($record);
		if (! $allowRemoved && $record->isRemoved()) {
			throw new StateException(sprintf(
				"Cannot use removed target for relation '%s'.",
				$this->relation->getName(),
			));
		}

		return $record;
	}

	/**
	 * @return array{0: ?ToManyRelationState, 1: ToManyRelationState}
	 */
	private function prepareManyCandidate(): array
	{
		$relationName = $this->relation->getName();
		$existing = $this->context->getRelations()->get($this->owner, $relationName);
		if ($existing !== null && ! $existing instanceof ToManyRelationState) {
			throw new StateException(sprintf(
				"Relation '%s' is already tracked with incompatible cardinality.",
				$relationName,
			));
		}

		$candidate = $existing !== null
			? clone $existing
			: new ToManyRelationState($this->owner, $relationName);

		if ($this->owner->isNew() && ! $candidate->isFullyLoaded()) {
			// A new owner starts with no database members, matching ToOneRelationState's known baseline.
			$candidate->markFullyLoaded();
		}

		return [$existing, $candidate];
	}

	/**
	 * @return array{0: ?ToOneRelationState, 1: ToOneRelationState}
	 */
	private function prepareOneCandidate(): array
	{
		$relationName = $this->relation->getName();
		$existing = $this->context->getRelations()->get($this->owner, $relationName);
		if ($existing !== null && ! $existing instanceof ToOneRelationState) {
			throw new StateException(sprintf(
				"Relation '%s' is already tracked with incompatible cardinality.",
				$relationName,
			));
		}

		$candidate = $existing !== null
			? clone $existing
			: new ToOneRelationState($this->owner, $relationName);

		return [$existing, $candidate];
	}

	/**
	 * @param array<string, RecordState> $pendingRecords
	 * @param list<array{0: RecordState, 1: array<string, mixed>}> $pendingKeyMerges
	 */
	private function commitPendingRecords(array $pendingRecords, array $pendingKeyMerges): void
	{
		$records = $this->context->getRecords();
		foreach ($pendingRecords as $record) {
			$records->add($record);
		}
		foreach ($pendingKeyMerges as [$record, $values]) {
			$record->mergeCleanValues($values);
		}
	}

	private function assertTargetCollection(RecordState $record): void
	{
		$expected = $this->relation->getCollection()->getName();
		$actual = $record->getCollection()->getName();
		if ($actual !== $expected) {
			throw new StateException(sprintf(
				"Relation '%s' expects targets from collection '%s', got '%s'.",
				$this->relation->getName(),
				$expected,
				$actual,
			));
		}
	}

	private function assertActiveOwner(): void
	{
		if ($this->owner->isRemoved()) {
			throw new StateException(sprintf(
				"Cannot edit relation '%s' because owner record in collection '%s' is marked for removal.",
				$this->relation->getName(),
				$this->owner->getCollection()->getName(),
			));
		}
	}

	private function assertMany(string $operation): void
	{
		$this->assertActiveOwner();
		if (! $this->relation->getCardinality()->isMany()) {
			throw new StateException(sprintf(
				"Cannot call %s() on to-one relation '%s'.",
				$operation,
				$this->relation->getName(),
			));
		}
	}

	private function assertSingle(string $operation): void
	{
		$this->assertActiveOwner();
		if (! $this->relation->getCardinality()->isSingle()) {
			throw new StateException(sprintf(
				"Cannot call %s() on to-many relation '%s'.",
				$operation,
				$this->relation->getName(),
			));
		}
	}
}
