<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\Session;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;
use Throwable;

/**
 * Explicit relation editor for a single owner record and relation.
 *
 * Accepts managed {@see RecordState} instances or tracked representation objects.
 * Other target formats (keys, scalar IDs) should be converted at the boundary
 * via {@see Session::identify()}.
 */
final class RelationEditor
{
	public function __construct(
		private readonly SessionContext $context,
		private readonly RepresentationSyncer $syncer,
		private readonly RecordState $owner,
		private readonly string $relationName,
		private readonly RelationInterface $definition,
		private readonly RepresentationSchema $relatedSchema,
	) {
	}

	/**
	 * Seed the known baseline before editing an existing owner's relation.
	 *
	 * @param iterable<object>|object|null $baseline
	 */
	public function baseline(iterable|object|null $baseline): self
	{
		if ($this->definition->getCardinality()->isMany()) {
			if (! is_iterable($baseline)) {
				throw new StateException(sprintf(
					"Baseline for to-many relation '%s' on collection '%s' must be an iterable of tracked objects or records.",
					$this->relationName,
					$this->owner->getCollection()->getName(),
				));
			}

			$records = $this->resolveUniqueMany($baseline);
			[$state, $hadState, $snapshot] = $this->prepareManyState();

			try {
				$state->seedBaseline($records, full: true);
			} catch (Throwable $exception) {
				$this->rollbackManyState($state, $hadState, $snapshot);

				throw $exception;
			}

			return $this;
		}

		if ($baseline !== null && ! is_object($baseline)) {
			throw new StateException(sprintf(
				"Baseline for to-one relation '%s' on collection '%s' must be a tracked object, RecordState, or null.",
				$this->relationName,
				$this->owner->getCollection()->getName(),
			));
		}

		$record = $baseline === null ? null : $this->resolveTarget($baseline);
		[$state, $hadState, $snapshot] = $this->prepareOneState();

		try {
			$state->seedBaseline($record);
		} catch (Throwable $exception) {
			$this->rollbackOneState($state, $hadState, $snapshot);

			throw $exception;
		}

		return $this;
	}

	public function attach(object ...$targets): RelationDiff
	{
		$this->requireMany('attach');
		$records = $this->resolveUniqueMany($targets);
		[$state, $hadState, $snapshot] = $this->prepareManyState();

		try {
			foreach ($records as $record) {
				$state->add($record);
			}
			$state->markExplicitlyEdited();

			return $this->diff();
		} catch (Throwable $exception) {
			$this->rollbackManyState($state, $hadState, $snapshot);

			throw $exception;
		}
	}

	public function detach(object ...$targets): RelationDiff
	{
		$this->requireMany('detach');
		$records = $this->resolveUniqueMany($targets, allowRemoved: true);
		[$state, $hadState, $snapshot] = $this->prepareManyState();

		try {
			foreach ($records as $record) {
				$state->remove($record);
			}
			$state->markExplicitlyEdited();

			return $this->diff();
		} catch (Throwable $exception) {
			$this->rollbackManyState($state, $hadState, $snapshot);

			throw $exception;
		}
	}

	/**
	 * @param iterable<object> $targets
	 */
	public function replace(iterable $targets): RelationDiff
	{
		$this->requireMany('replace');
		$records = $this->resolveUniqueMany($targets);
		[$state, $hadState, $snapshot] = $this->prepareManyState();

		try {
			if (! $state->isFullyLoaded()) {
				if (! $this->owner->isNew()) {
					throw new StateException(sprintf(
						"Cannot replace relation '%s' on existing owner '%s' without a full baseline; call baseline() first.",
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

			$state->markExplicitlyEdited();

			return $this->diff();
		} catch (Throwable $exception) {
			$this->rollbackManyState($state, $hadState, $snapshot);

			throw $exception;
		}
	}

	public function set(?object $target): RelationDiff
	{
		$this->requireSingle('set');
		$record = $target === null ? null : $this->resolveTarget($target);
		[$state, $hadState, $snapshot] = $this->prepareOneState();

		try {
			if ($this->definition instanceof HasOneRelation && ! $this->owner->isNew() && ! $state->isBaselineKnown()) {
				throw new StateException(sprintf(
					"Cannot edit has-one relation '%s' on existing owner '%s' without a known baseline; call baseline() first.",
					$this->relationName,
					$this->owner->getCollection()->getName(),
				));
			}

			$state->set($record);
			$state->markExplicitlyEdited();

			return $this->diff();
		} catch (Throwable $exception) {
			$this->rollbackOneState($state, $hadState, $snapshot);

			throw $exception;
		}
	}

	public function clear(): RelationDiff
	{
		$this->requireSingle('clear');

		return $this->set(null);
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
			);
		}

		$baseline = $state->getBaselineTarget();
		$current = $state->getTarget();
		$unchanged = RelationMemberIdentity::same($baseline, $current);

		return new RelationDiff(
			owner: $this->owner,
			relationName: $this->relationName,
			added: ! $unchanged && $current !== null ? [$current] : [],
			removed: ! $unchanged && $baseline !== null ? [$baseline] : [],
			current: $current === null ? [] : [$current],
			baseline: $baseline === null ? [] : [$baseline],
		);
	}

	/**
	 * @return array{0: ToManyRelationState, 1: bool, 2: array<string, mixed>}
	 */
	private function prepareManyState(): array
	{
		$this->syncer->snapshotRelationBaselines($this->context, $this->owner, $this->relationName);
		$relations = $this->context->getRelations();
		$hadState = $relations->has($this->owner, $this->relationName);
		$state = $relations->getOrCreate(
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

		return [$state, $hadState, $state->createSnapshot()];
	}

	/**
	 * @param array<string, mixed> $snapshot
	 */
	private function rollbackManyState(ToManyRelationState $state, bool $hadState, array $snapshot): void
	{
		$state->restoreSnapshot($snapshot);
		if (! $hadState) {
			$this->context->getRelations()->remove($this->owner, $this->relationName);
		}
	}

	/**
	 * @return array{0: ToOneRelationState, 1: bool, 2: array<string, mixed>}
	 */
	private function prepareOneState(): array
	{
		$this->syncer->snapshotRelationBaselines($this->context, $this->owner, $this->relationName);
		$relations = $this->context->getRelations();
		$hadState = $relations->has($this->owner, $this->relationName);
		$state = $relations->getOrCreate(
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

		return [$state, $hadState, $state->createSnapshot()];
	}

	/**
	 * @param array<string, mixed> $snapshot
	 */
	private function rollbackOneState(ToOneRelationState $state, bool $hadState, array $snapshot): void
	{
		$state->restoreSnapshot($snapshot);
		if (! $hadState) {
			$this->context->getRelations()->remove($this->owner, $this->relationName);
		}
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
			$record = $target;
			$stored = $this->context->getRecords()->getByStateHash($record->getStateHash());
			if ($stored !== $record) {
				throw new StateException(sprintf(
					"Cannot use unmanaged RecordState in relation '%s' on collection '%s'.",
					$this->relationName,
					$this->owner->getCollection()->getName(),
				));
			}
		} else {
			$tracked = $this->context->getRepresentations()->get($target);
			if (! $tracked instanceof RepresentationState) {
				throw new SyncException(sprintf(
					"Relation '%s' target object is not tracked. Identify or sync the object first.",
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

		$expectedCollection = $this->definition->getCollection()->getName();
		$actualCollection = $record->getCollection()->getName();
		if ($actualCollection !== $expectedCollection) {
			throw new StateException(sprintf(
				"Relation '%s' expects targets from collection '%s', got '%s'.",
				$this->relationName,
				$expectedCollection,
				$actualCollection,
			));
		}

		if (! $allowRemoved && $record->isRemoved()) {
			throw new StateException(sprintf(
				"Cannot link removed record from collection '%s' into relation '%s'.",
				$expectedCollection,
				$this->relationName,
			));
		}

		return $record;
	}
}
