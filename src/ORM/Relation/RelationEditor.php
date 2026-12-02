<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\SessionIntentAdmitter;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;
use Throwable;

/**
 * Explicit relation membership editor for a single owner record and relation.
 */
final class RelationEditor
{
	public function __construct(
		private readonly SessionContext $context,
		private readonly SessionIntentAdmitter $admitter,
		private readonly RecordState $owner,
		private readonly string $relationName,
		private readonly RelationInterface $definition,
		private readonly RelationPersistencePlannerInterface $planner,
		private readonly RepresentationSchema $relatedSchema,
	) {
	}

	public function attach(object ...$targets): self
	{
		$this->requireMany('attach');
		$this->assertMutableOwner();
		$snapshot = $this->context->createSnapshot();

		try {
			$records = $this->resolveUniqueMany($targets);
			$state = $this->manyState();
			foreach ($records as $record) {
				$state->add($record);
			}
			$this->planner->validateState($this->definition, $state);
		} catch (Throwable $exception) {
			$this->context->restoreSnapshot($snapshot);

			throw $exception;
		}

		return $this;
	}

	public function detach(object ...$targets): self
	{
		$this->requireMany('detach');
		$this->assertMutableOwner();
		$snapshot = $this->context->createSnapshot();

		try {
			$records = $this->resolveUniqueMany($targets, allowRemoved: true);
			$state = $this->manyState();
			foreach ($records as $record) {
				$state->remove($record);
			}
			$this->planner->validateState($this->definition, $state);
		} catch (Throwable $exception) {
			$this->context->restoreSnapshot($snapshot);

			throw $exception;
		}

		return $this;
	}

	/**
	 * @param iterable<object> $targets
	 */
	public function replace(iterable $targets): self
	{
		$this->requireMany('replace');
		$this->assertMutableOwner();
		$snapshot = $this->context->createSnapshot();

		try {
			$records = $this->resolveUniqueMany($targets);
			$state = $this->manyState();
			if (! $state->isFullyLoaded()) {
				if (! $this->owner->isNew()) {
					throw new StateException(sprintf(
						"Cannot replace relation '%s' on existing owner '%s' without a full relation load.",
						$this->relationName,
						$this->owner->getCollection()->getName(),
					));
				}
				$state->markFullyLoaded();
			}

			$desiredKeys = [];
			foreach ($records as $record) {
				$desiredKeys[RelationMemberIdentity::key($record)] = true;
			}

			foreach ($state->getItems() as $known) {
				if (! isset($desiredKeys[RelationMemberIdentity::key($known)])) {
					$state->remove($known);
				}
			}

			foreach ($records as $record) {
				$state->add($record);
			}

			$this->planner->validateState($this->definition, $state);
		} catch (Throwable $exception) {
			$this->context->restoreSnapshot($snapshot);

			throw $exception;
		}

		return $this;
	}

	public function set(?object $target): self
	{
		$this->requireSingle('set');
		if ($target === null) {
			return $this->clear();
		}

		$this->assertMutableOwner();
		$snapshot = $this->context->createSnapshot();

		try {
			$record = $this->resolveTarget($target);
			$state = $this->oneState();
			$state->set($record);
			$this->planner->validateState($this->definition, $state);
		} catch (Throwable $exception) {
			$this->context->restoreSnapshot($snapshot);

			throw $exception;
		}

		return $this;
	}

	public function clear(): self
	{
		if ($this->definition->getCardinality()->isMany()) {
			return $this->replace([]);
		}

		$this->assertMutableOwner();
		$snapshot = $this->context->createSnapshot();

		try {
			$state = $this->oneState();
			$state->clear();
			$this->planner->validateState($this->definition, $state);
		} catch (Throwable $exception) {
			$this->context->restoreSnapshot($snapshot);

			throw $exception;
		}

		return $this;
	}

	public function diff(): RelationDiff
	{
		$state = $this->context->getRelations()->get($this->owner, $this->relationName);
		if ($state === null) {
			return new RelationDiff($this->owner, $this->relationName);
		}

		if ($state instanceof ToManyRelationState) {
			return new RelationDiff(
				owner: $this->owner,
				relationName: $this->relationName,
				added: $state->getAdded(),
				removed: $state->getRemoved(),
				current: $state->getItems(),
				baseline: $state->getBaselineItems(),
				changed: $state->hasChanges(),
			);
		}

		$baseline = $state->getBaselineTarget();
		$current = $state->getTarget();
		if (! $state->hasChanges()) {
			return new RelationDiff(
				owner: $this->owner,
				relationName: $this->relationName,
				added: [],
				removed: [],
				current: $current === null ? [] : [$current],
				baseline: $baseline === null ? [] : [$baseline],
				changed: false,
			);
		}

		return new RelationDiff(
			owner: $this->owner,
			relationName: $this->relationName,
			added: $current === null ? [] : [$current],
			removed: $baseline === null ? [] : [$baseline],
			current: $current === null ? [] : [$current],
			baseline: $baseline === null ? [] : [$baseline],
			changed: true,
		);
	}

	private function assertMutableOwner(): void
	{
		if ($this->owner->isRemoved()) {
			throw new StateException(sprintf(
				"Cannot edit relation '%s' on removed record in collection '%s'.",
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}
	}

	private function manyState(): ToManyRelationState
	{
		$state = $this->context->getRelations()->getOrCreate(
			$this->owner,
			$this->relationName,
			RelationCardinality::MANY,
			$this->relatedSchema,
		);
		if (! $state instanceof ToManyRelationState) {
			throw new StateException(sprintf(
				"Relation '%s' is not tracked as a to-many relation state.",
				$this->relationName,
			));
		}

		return $state;
	}

	private function oneState(): ToOneRelationState
	{
		$state = $this->context->getRelations()->getOrCreate(
			$this->owner,
			$this->relationName,
			RelationCardinality::SINGLE,
			$this->relatedSchema,
		);
		if (! $state instanceof ToOneRelationState) {
			throw new StateException(sprintf(
				"Relation '%s' is not tracked as a to-one relation state.",
				$this->relationName,
			));
		}

		return $state;
	}

	private function requireMany(string $operation): void
	{
		if (! $this->definition->getCardinality()->isMany()) {
			throw new StateException(sprintf(
				"Cannot call %s() on to-one relation '%s' of collection '%s'.",
				$operation,
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}
	}

	private function requireSingle(string $operation): void
	{
		if (! $this->definition->getCardinality()->isSingle()) {
			throw new StateException(sprintf(
				"Cannot call %s() on to-many relation '%s' of collection '%s'.",
				$operation,
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}
	}

	/**
	 * @param iterable<mixed> $targets
	 * @return list<RecordState>
	 */
	private function resolveUniqueMany(iterable $targets, bool $allowRemoved = false): array
	{
		$unique = [];
		foreach ($targets as $target) {
			if (! is_object($target)) {
				throw new StateException(sprintf(
					"Relation '%s' targets must be tracked objects or RecordState instances.",
					$this->relationName,
				));
			}
			$record = $this->resolveTarget($target, $allowRemoved);
			$unique[RelationMemberIdentity::key($record)] ??= $record;
		}

		return array_values($unique);
	}

	private function resolveTarget(object $target, bool $allowRemoved = false): RecordState
	{
		if ($target instanceof RecordState) {
			$stored = $this->context->getRecords()->getByStateHash($target->getStateHash());
			if ($stored !== $target) {
				throw new StateException(sprintf(
					"Cannot use unmanaged RecordState in relation '%s' on collection '%s'.",
					$this->relationName,
					$this->owner->getCollection()->getName(),
				));
			}
			$record = $target;
		} else {
			$intent = $this->context->getIntents()->get($target);
			if (! $this->context->getRepresentations()->has($target)) {
				if ($intent === null) {
					throw new SyncException(sprintf(
						"Relation '%s' target object is not tracked. Identify, stage, or sync the object first.",
						$this->relationName,
					));
				}
				$this->admitter->applyIntent(
					$this->context,
					$target,
					$intent->getSchema() === null ? $this->relatedSchema : null,
				);
			} elseif ($intent !== null) {
				$this->admitter->applyIntent($this->context, $target, null);
			}

			$tracked = $this->context->getRepresentations()->get($target);
			if (! $tracked instanceof RepresentationState) {
				throw new SyncException(sprintf(
					"Relation '%s' target object is not tracked. Identify, stage, or sync the object first.",
					$this->relationName,
				));
			}

			$record = $tracked->getRootRecord() ?? $tracked->getSingleRecord();
			if (! $record instanceof RecordState) {
				throw new StateException(sprintf(
					"Tracked target object for relation '%s' cannot be resolved to a single RecordState.",
					$this->relationName,
				));
			}
		}

		$this->planner->validateTarget($this->definition, $record);

		if (! $allowRemoved && $record->isRemoved()) {
			throw new StateException(sprintf(
				"Cannot link removed record from collection '%s' into relation '%s'.",
				$record->getCollection()->getName(),
				$this->relationName,
			));
		}

		return $record;
	}
}
