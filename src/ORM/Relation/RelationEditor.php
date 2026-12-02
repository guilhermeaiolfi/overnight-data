<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use Closure;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;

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
		private readonly RepresentationSchema $relatedSchema,
		private readonly Closure $admitIntent,
		private readonly RelationPersistencePlanner $relationPlanner = new RelationPersistencePlanner(),
	) {
	}

	/**
	 * @param object|array<array-key, mixed>|int|string $target
	 */
	public function attach(object|array|int|string $target): self
	{
		$this->assertMany('attach');

		$this->context->atomic(function () use ($target): void {
			$state = $this->getOrCreateManyState();
			$state->add($this->resolveTarget($target, allowRemoved: false));
			$this->validateState($state);
		});

		return $this;
	}

	/**
	 * @param object|array<array-key, mixed>|int|string $target
	 */
	public function detach(object|array|int|string $target): self
	{
		$this->assertMany('detach');

		$this->context->atomic(function () use ($target): void {
			$state = $this->getOrCreateManyState();
			$state->remove($this->resolveTarget($target, allowRemoved: true));
			$this->validateState($state);
		});

		return $this;
	}

	/**
	 * @param iterable<object|array<array-key, mixed>|int|string> $targets
	 */
	public function replace(iterable $targets): self
	{
		$this->assertMany('replace');

		$this->context->atomic(function () use ($targets): void {
			$state = $this->getOrCreateManyState();
			$resolved = [];
			foreach ($targets as $target) {
				$resolved[] = $this->resolveTarget($target, allowRemoved: false);
			}
			$state->replace($resolved);
			$this->validateState($state);
		});

		return $this;
	}

	/**
	 * @param object|array<array-key, mixed>|int|string|null $target
	 */
	public function set(object|array|int|string|null $target): self
	{
		$this->assertSingle('set');

		$this->context->atomic(function () use ($target): void {
			$state = $this->context->getRelations()->getOrCreateOne(
				$this->owner,
				$this->relation->getName(),
				$this->relatedSchema,
			);
			$record = $target === null ? null : $this->resolveTarget($target, allowRemoved: false);
			$state->set($record);
			$this->validateState($state);
		});

		return $this;
	}

	public function clear(): self
	{
		$this->assertSingle('clear');

		return $this->set(null);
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
	 * @param object|array<array-key, mixed>|int|string $target
	 */
	private function resolveTarget(object|array|int|string $target, bool $allowRemoved): RecordState
	{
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
			if ($allowRemoved) {
				$existing = $this->context->getRecords()->get($key);
				if ($existing !== null) {
					return $existing;
				}
			}

			return $this->context->getRecords()->bindClean($key, $key->getValues(), sprintf(
				"Cannot reference target key '%s' for relation '%s' because it is already tracked as removed.",
				$key->getDebugString(),
				$this->relation->getName(),
			));
		}

		if ($this->context->getIntents()->has($target)) {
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

	private function validateState(RelationStateInterface $state): void
	{
		$this->planner->validate($this->relation, $state);
		$this->relationPlanner->validate($this->context);
	}

	private function getOrCreateManyState(): ToManyRelationState
	{
		$state = $this->context->getRelations()->getOrCreateMany(
			$this->owner,
			$this->relation->getName(),
			$this->relatedSchema,
		);
		if ($this->owner->isNew() && ! $state->isFullyLoaded()) {
			// A new owner starts with no database members, matching ToOneRelationState's known baseline.
			$state->markFullyLoaded();
		}

		return $state;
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
