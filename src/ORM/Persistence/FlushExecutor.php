<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RequiresEmptyTarget;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\FlushHooks;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\WriteScopePlan;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Exception\PostCommitPublicationException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\Internal\FlushAttempt;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\Representation\Sync\StagedSync;
use ON\Data\ORM\Session;
use ON\Data\ORM\SessionCheckpoint;
use ON\Data\ORM\SessionContext;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use stdClass;
use Throwable;
use UnitEnum;

final class FlushExecutor
{
	private CommandExecutorInterface $executor;
	private RepresentationSyncer $syncer;
	private FlushPlanner $planner;
	private FieldGeneratorApplier $fieldGenerators;

	public function __construct(
		CommandExecutorInterface $executor,
		?RepresentationSyncer $syncer = null,
		?FlushPlanner $planner = null,
		private ?FlushObserverInterface $observer = null,
		?FieldGeneratorApplier $fieldGenerators = null,
	) {
		$this->executor = $executor;
		$this->syncer = $syncer ?? new RepresentationSyncer();
		$this->planner = $planner ?? new FlushPlanner();
		$this->fieldGenerators = $fieldGenerators ?? new FieldGeneratorApplier();
	}

	public function getObserver(): ?FlushObserverInterface
	{
		return $this->observer;
	}

	public function withObserver(?FlushObserverInterface $observer): self
	{
		$flusher = clone $this;
		$flusher->observer = $observer;

		return $flusher;
	}

	/**
	 * Low-level flush directly from a SessionContext without operation policies/behaviors.
	 *
	 * @param (Closure(): void)|null $prepare
	 * @param (Closure(FlushResult): void)|null $beforeCommit
	 * @param (Closure(FlushResult): void)|null $afterCommit
	 */
	public function flush(
		SessionContext $context,
		?string $label = null,
		?Closure $prepare = null,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $beforeCommit = null,
		?Closure $afterCommit = null,
	): FlushResult {
		$executor = $this->requireTransactionalExecutor($context);

		return $this->observe($label, function () use ($context, $executor, $prepare, $transformer, $beforeCommit, $afterCommit, $label): FlushResult {
			$prepare?->__invoke();
			$sync = $this->syncer->plan($context);

			return $this->executePrepared(
				$context,
				$executor,
				$sync,
				ChangeSet::capture($context, $sync->getRecordFieldUpdates()),
				$transformer,
				null,
				null,
				null,
				$beforeCommit,
				$afterCommit,
				$label,
			);
		});
	}

	/**
	 * Full session flush coordinating synchronization, authorization, behavior hooks,
	 * linear planning, transactional execution, and post-commit reconciliation.
	 *
	 * @internal
	 * @param Closure(): void $admit
	 * @param (Closure(CollectionInterface, ?ScopeContext): SelectQuery)|null $queryFactory
	 * @param array<string, UnitEnum> $permissions
	 * @param Closure(): void $clearPermissions
	 * @param (Closure(FlushResult): void)|null $beforeCommit
	 * @param (Closure(FlushResult): void)|null $afterCommit
	 */
	public function flushSession(
		Session $session,
		Execution $execution,
		ScopeContext $scopes,
		?Closure $queryFactory,
		array $permissions,
		Closure $admit,
		Closure $clearPermissions,
		?string $label = null,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $beforeCommit = null,
		?Closure $afterCommit = null,
	): FlushResult {
		$context = $session->getContext();
		$executor = $this->requireTransactionalExecutor($context);
		$admit();
		$sync = $this->syncer->plan($context);
		$changeSet = ChangeSet::capture($context, $sync->getRecordFieldUpdates());

		$validateAndBeforeCommit = $execution->validator === null && $beforeCommit === null
			? null
			: static function (FlushResult $result) use ($execution, $beforeCommit): void {
				$execution->validator?->validateFlushResult($result);
				$beforeCommit?->__invoke($result);
			};

		$flushId = new stdClass();
		$operations = $this->requiresOperations($context, $execution, $scopes, $permissions)
			? $this->buildAndAuthorizeOperations($changeSet, $execution, $permissions, $flushId)
			: [];

		if ($operations === []) {
			$this->guardCreates($context, $queryFactory);

			return $this->observe($label, fn (): FlushResult => $this->executePrepared(
				$context,
				$executor,
				$sync,
				$changeSet,
				$transformer,
				null,
				null,
				null,
				$validateAndBeforeCommit,
				static function (FlushResult $result) use ($clearPermissions, $afterCommit): void {
					$clearPermissions();
					$afterCommit?->__invoke($result);
				},
				$label,
			));
		}

		$checkpoint = SessionCheckpoint::capture($context);
		$hooks = new FlushHooks($execution->behaviors);
		/** @var array<string, WriteScopePlan> $scopePlans */
		$scopePlans = [];
		/** @var array<string, array<string, mixed>> $derivedFieldUpdates */
		$derivedFieldUpdates = [];
		$committed = false;

		$planFor = static function (?string $hash, ?string $owner) use (&$scopePlans): ?WriteScopePlan {
			if ($hash !== null && isset($scopePlans[$hash])) {
				return $scopePlans[$hash];
			}
			if ($owner !== null && isset($scopePlans[$owner])) {
				return $scopePlans[$owner];
			}
			$first = array_key_first($scopePlans);

			return $first === null ? null : $scopePlans[$first];
		};

		try {
			$next = function () use (
				$session,
				$context,
				$executor,
				$execution,
				$queryFactory,
				$admit,
				$clearPermissions,
				$sync,
				$changeSet,
				$operations,
				$hooks,
				$flushId,
				$transformer,
				$validateAndBeforeCommit,
				$afterCommit,
				$label,
				$planFor,
				&$scopePlans,
				&$derivedFieldUpdates,
				&$committed,
			): FlushResult {
				$staged = $sync->stageForFlush($context, $derivedFieldUpdates);
				$hadParticipants = $hooks->hasParticipants();
				if ($hadParticipants) {
					$hooks->beforeFlush($session);
					$admit();
				}
				$this->guardCreates($context, $queryFactory);

				$effectiveChangeSet = ($derivedFieldUpdates !== [] || $hadParticipants)
					? ChangeSet::capture($context, $staged->getRecordFieldUpdates())
					: $changeSet;

				/** @var array<int, true> $scopedWriteIds */
				$scopedWriteIds = [];

				$transformPhase = static function (FlushPlan $plan) use ($execution, $operations, $hooks, $flushId, $planFor, &$scopePlans, &$scopedWriteIds): void {
					foreach ($operations as [$record, $opContext]) {
						$effectiveRecord = $plan->getChangeSet()->getRecord($record->getStateHash()) ?? $record;
						$hooks->planOperation($plan, $effectiveRecord, $opContext);
					}

					foreach (array_keys($plan->getWrites()) as $id) {
						if (! $plan->has($id)) {
							continue;
						}
						$effect = $plan->get($id);
						$record = $effect->record;
						if ($execution->authorize && $record?->isClean() && ! isset($scopePlans[$record->getStateHash()])) {
							$action = $effect->operation === RowEffectOperation::Delete ? Action::Delete : Action::Update;
							$execution->authorize(new OperationContext($effect->collection, $action, $execution->user, $record->getKey(), $effect->getValues(), flushId: $flushId));
						}
						$scopePlan = $planFor($record?->getStateHash(), $effect->relationOwnerHash);
						if ($scopePlan === null) {
							continue;
						}
						if ($effect->operation !== RowEffectOperation::Insert) {
							foreach ($scopePlan->forEffect($effect) as $scope) {
								$effect = $effect->where($scope->condition($effect->getFieldSource()));
								$plan->replace($id, $effect);
							}
						}
						$scopedWriteIds[$id] = true;
						$hooks->transformWrite($plan, $id, $scopePlan->context);
					}
				};

				$afterTransform = static function (FlushPlan $plan) use ($execution, $planFor, &$scopedWriteIds): void {
					foreach ($plan->getWrites() as $id => $effect) {
						if (isset($scopedWriteIds[$id]) || $effect->operation === RowEffectOperation::Insert) {
							continue;
						}
						$scopePlan = $planFor($effect->record?->getStateHash(), $effect->relationOwnerHash);
						if ($scopePlan === null) {
							continue;
						}
						foreach ($scopePlan->forEffect($effect) as $scope) {
							$effect = $effect->where($scope->condition($effect->getFieldSource()));
							$plan->replace($id, $effect);
						}
					}

					if ($execution->validatePlan) {
						$execution->validator?->validatePlan($plan);
					}
				};

				$onBeforeCommit = static function (FlushResult $result) use ($hooks, $planFor): void {
					foreach ($result->getExecutedWrites() as $write) {
						$scopePlan = $planFor($write->record?->getStateHash(), $write->relationOwnerHash);
						if ($scopePlan !== null && $write->wasApplied()) {
							$hooks->beforeWrite($write, $scopePlan->context);
						}
					}
				};

				$onAfterCommit = static function (FlushResult $result) use ($hooks, $planFor, $clearPermissions, $afterCommit, &$committed): void {
					$committed = true;
					$clearPermissions();
					foreach ($result->getExecutedWrites() as $write) {
						$scopePlan = $planFor($write->record?->getStateHash(), $write->relationOwnerHash);
						if ($scopePlan !== null && $write->wasApplied()) {
							$hooks->afterWrite($write, $scopePlan->context);
						}
					}
					$hooks->afterCommit($result);
					$afterCommit?->__invoke($result);
				};

				return $this->observe($label, fn (): FlushResult => $this->executePrepared(
					$context,
					$executor,
					$staged,
					$effectiveChangeSet,
					$transformer,
					$transformPhase,
					$afterTransform,
					$onBeforeCommit,
					$validateAndBeforeCommit,
					$onAfterCommit,
					$label,
				));
			};

			$runStep = function (RecordSnapshot $record, OperationContext $opContext, array $collections, Closure $continue) use (
				$execution,
				$scopes,
				$queryFactory,
				$hooks,
				&$scopePlans,
				&$derivedFieldUpdates,
			): FlushResult {
				return $execution->behaviors->run($opContext, function () use (
					$record,
					$opContext,
					$collections,
					$execution,
					$scopes,
					$queryFactory,
					$hooks,
					&$scopePlans,
					&$derivedFieldUpdates,
					$continue,
				): FlushResult {
					$this->prepareOperation($record, $opContext, $collections, $execution, $scopes, $queryFactory, $hooks, $scopePlans, $derivedFieldUpdates);

					return $continue();
				});
			};

			foreach (array_reverse($operations) as [$record, $opContext, $collections]) {
				$continue = $next;
				$next = static fn (): FlushResult => $runStep($record, $opContext, $collections, $continue);
			}

			return $next();
		} catch (Throwable $failure) {
			if (! $committed) {
				$checkpoint->restore();
				$hooks->afterRollback($failure);
			}

			throw $failure;
		}
	}

	/** @param array<string, UnitEnum> $permissions */
	private function requiresOperations(SessionContext $context, Execution $execution, ScopeContext $scopes, array $permissions): bool
	{
		if ($execution->authorize || ! $scopes->isEmpty() || $permissions !== []) {
			return true;
		}
		foreach ($context->getRecords()->getAll() as $record) {
			if ($execution->appliesTo($record->getCollection()->getRegistry())) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array<string, UnitEnum> $permissions
	 * @return list<array{RecordSnapshot, OperationContext, list<CollectionInterface>}>
	 */
	private function buildAndAuthorizeOperations(ChangeSet $changeSet, Execution $execution, array $permissions, object $flushId): array
	{
		$links = $nested = [];
		foreach ($changeSet->getRelationChanges() as $change) {
			$owner = $change->getOwner()->getStateHash();
			$targets = $change instanceof ToManyRelationChange
				? $change->getAdded()
				: ($change instanceof ToOneRelationChange ? [$change->getTarget()] : []);
			$name = $change->getRelationName();
			$links[$owner][$name] = [];
			foreach ($targets as $target) {
				if ($target !== null && $target->isNew()) {
					$links[$owner][$name][] = $target;
					$nested[$target->getStateHash()] = $target;
				}
			}
		}

		$roots = $operations = $seen = [];
		foreach ($changeSet->getAllRecords() as $record) {
			$hash = $record->getStateHash();
			if (! isset($nested[$hash]) && (! $record->isClean() || isset($links[$hash]) || isset($permissions[$hash]))) {
				$roots[$hash] = $record;
			}
		}

		foreach ($roots + $nested as $hash => $record) {
			if (isset($seen[$hash])) {
				continue;
			}
			$collections = [$record->getCollection()];
			$opContext = $this->authorizeRecord($record, $links, $seen, $collections, $execution, $permissions, $flushId);
			if (isset($first)) {
				$execution->behaviors->shareHandlers($first, $opContext);
			}
			$first ??= $opContext;
			$operations[] = [$record, $opContext, $collections];
		}

		return $operations;
	}

	/**
	 * @param array<string, array<string, list<RecordSnapshot>>> $links
	 * @param array<string, true> $seen
	 * @param list<CollectionInterface> $collections
	 * @param array<string, UnitEnum> $permissions
	 */
	private function authorizeRecord(
		RecordSnapshot $record,
		array $links,
		array &$seen,
		array &$collections,
		Execution $execution,
		array $permissions,
		object $flushId,
		?OperationContext $parent = null,
		?string $relation = null,
	): OperationContext {
		$hash = $record->getStateHash();
		$seen[$hash] = true;
		$action = $record->isRemoved() ? Action::Delete : ($record->isNew() ? Action::Create : Action::Update);
		$data = $record->isRemoved() ? [] : $record->getDirtyValues();
		foreach ($links[$hash] ?? [] as $name => $targets) {
			$definition = $record->getCollection()->getRelation($name);
			$collections[] = $definition->getCollection();
			if ($definition instanceof MembershipCollectionsInterface) {
				array_push($collections, ...$definition->getMembershipCollections());
			}
			$items = array_map(static fn (RecordSnapshot $child): array => $child->getValues(), $targets);
			$data[$name] = $definition->getCardinality()->isMany() ? $items : ($items[0] ?? null);
		}

		$permission = $permissions[$hash] ?? null;
		if ($permission !== null && ($data !== [] || $parent !== null || $execution->behaviors->operationFor($record->getCollection(), $permission) !== $action)) {
			throw AccessDeniedException::forUser($execution->user);
		}

		$opContext = new OperationContext($record->getCollection(), $action, $execution->user, $record->getKey(), $data, parent: $parent, relation: $relation, permission: $permission, flushId: $flushId);
		$execution->authorize($opContext);

		foreach ($links[$hash] ?? [] as $name => $targets) {
			foreach ($targets as $child) {
				$id = $child->getStateHash();
				if (! isset($seen[$id])) {
					$childContext = $this->authorizeRecord($child, $links, $seen, $collections, $execution, $permissions, $flushId, $opContext, $name);
					$opContext->recordParents[$id] = $hash;
					$opContext->recordParents += $childContext->recordParents;
				}
			}
		}

		return $opContext;
	}

	/**
	 * @param list<CollectionInterface> $collections
	 * @param (Closure(CollectionInterface, ?ScopeContext): SelectQuery)|null $queryFactory
	 * @param array<string, WriteScopePlan> $scopePlans
	 * @param array<string, array<string, mixed>> $derivedFieldUpdates
	 */
	private function prepareOperation(
		RecordSnapshot $record,
		OperationContext $opContext,
		array $collections,
		Execution $execution,
		ScopeContext $scopes,
		?Closure $queryFactory,
		FlushHooks $hooks,
		array &$scopePlans,
		array &$derivedFieldUpdates,
	): void {
		$scopePlan = $execution->planner->planForWrite($scopes, $opContext, $execution->authorize, $collections);
		$collection = $opContext->collection;
		if ($opContext->key !== null && ($execution->authorize || $scopePlan->scopes->activeForRoot($collection) !== [])) {
			if ($queryFactory === null) {
				throw new StateException('A scoped owner check requires a query executor.');
			}
			$query = $queryFactory($collection, $scopePlan->scopes);
			$query->select(...array_map($query->field(...), $collection->getPrimaryKey()));
			if ($query->fetchOne($opContext->key) === null) {
				throw AccessDeniedException::forUser($opContext->user);
			}
		}
		if ($opContext->permission !== $opContext->operation && $opContext->operation === Action::Update && $opContext->data === []) {
			throw new LogicException("Behavior permission '{$opContext->permission->name}' must supply write data.");
		}
		$hash = $record->getStateHash();
		if ($opContext->operation !== Action::Delete) {
			foreach (array_filter($opContext->data, $collection->hasField(...), ARRAY_FILTER_USE_KEY) as $field => $value) {
				if (! $record->hasValue($field) || $record->getValue($field) !== $value) {
					$derivedFieldUpdates[$hash][$field] = $value;
				}
			}
		}
		$scopePlans[$hash] = $scopePlan;
		foreach ($opContext->recordParents as $child => $_) {
			$scopePlans[$child] = $scopePlan;
		}
		$hooks->register($opContext, $collections);
	}

	/** @param (Closure(CollectionInterface, ?ScopeContext): SelectQuery)|null $queryFactory */
	private function guardCreates(SessionContext $context, ?Closure $queryFactory): void
	{
		foreach ($context->getRelations()->getChanged() as $state) {
			if (! $state instanceof ToOneRelationState || ! $state->isNestedCreate() || $state->getOwner()->isNew()) {
				continue;
			}
			$owner = $state->getOwner();
			$name = $state->getRelationName();
			$collection = $owner->getCollection();
			$relation = $collection->getRelation($name);
			if (! $relation instanceof RequiresEmptyTarget) {
				continue;
			}
			if (! $state->isBaselineKnown() && $queryFactory !== null && $owner->hasKey()) {
				$query = $queryFactory($collection, null);
				$query->select(...array_map($query->field(...), $collection->getPrimaryKey()));
				$query->relation($name)->select(...$relation->getCollection()->getPrimaryKey());
				$row = $query->fetchOne($owner->getKey());
				if (is_array($row) && array_key_exists($name, $row) && $row[$name] === null) {
					$state->mergeBaseline(null, true);
				} elseif ($row !== null) {
					throw new InvalidArgumentException("Relation '$name' already has a related record.");
				}
			}
			if (! $state->isBaselineKnown()) {
				throw new StateException("Relation '$name' requires a known baseline before changing an existing owner.");
			}
			if ($state->getBaselineTarget() !== null) {
				throw new InvalidArgumentException("Relation '$name' already has a related record.");
			}
		}
	}

	private function requireTransactionalExecutor(SessionContext $context): TransactionalCommandExecutorInterface
	{
		$executor = $this->executor;
		if (! $executor instanceof TransactionalCommandExecutorInterface) {
			throw new NonTransactionalFlushException(sprintf(
				"Flush requires a command executor that implements %s; '%s' does not. Non-transactional flush is not supported.",
				TransactionalCommandExecutorInterface::class,
				$this->executor::class,
			));
		}
		$context->assertNoPendingFlush('flush session');
		if ($executor->isInTransaction() === true) {
			throw new PersistenceException('Flush requires an outermost transaction; the executor already has an active transaction.');
		}

		return $executor;
	}

	/** @param Closure(): FlushResult $action */
	private function observe(?string $label, Closure $action): FlushResult
	{
		$this->observer?->beginFlush($label);
		$failure = null;

		try {
			return $action();
		} catch (Throwable $exception) {
			$failure = $exception;

			throw $exception;
		} finally {
			if ($this->observer !== null) {
				try {
					$this->observer->endFlush();
				} catch (Throwable $endFlushException) {
					if ($failure === null) {
						throw $endFlushException;
					}
				}
			}
		}
	}

	/**
	 * @param (Closure(FlushPlan): void)|null $transformPhase
	 * @param (Closure(FlushPlan): void)|null $afterTransform
	 * @param (Closure(FlushResult): void)|null $onBeforeCommit
	 * @param (Closure(FlushResult): void)|null $beforeCommit
	 * @param (Closure(FlushResult): void)|null $afterCommit
	 */
	private function executePrepared(
		SessionContext $context,
		TransactionalCommandExecutorInterface $executor,
		StagedSync $stagedSync,
		ChangeSet $changeSet,
		?FlushPlanTransformerInterface $transformer,
		?Closure $transformPhase,
		?Closure $afterTransform,
		?Closure $onBeforeCommit,
		?Closure $beforeCommit,
		?Closure $afterCommit,
		?string $label,
	): FlushResult {
		$context->beginPendingFlush();
		$publicationFailure = null;

		try {
			$reconciliation = $stagedSync->reconciliation();
			$reconciliation->observeAdmitted($context->getRepresentations());
			$plan = $this->planner->plan($changeSet, $transformer, $transformPhase, $afterTransform);
			$attempt = new FlushAttempt($plan, $this->observer, $this->fieldGenerators);

			if ($plan->isEmpty() && $beforeCommit === null) {
				$result = new FlushResult($stagedSync->getSyncPlans(), [], $changeSet);
			} else {
				$result = $executor->transaction(static function () use ($executor, $plan, $attempt, $context, $stagedSync, $changeSet, $beforeCommit, $onBeforeCommit, $reconciliation): FlushResult {
					if (! $plan->isEmpty()) {
						$attempt->execute($executor);
						$attempt->validatePublication($context);
					}
					$result = new FlushResult($stagedSync->getSyncPlans(), $attempt->getExecutedWrites(), $changeSet);
					if (! $plan->isEmpty()) {
						$onBeforeCommit?->__invoke($result);
					}
					$beforeCommit?->__invoke($result);
					$reconciliation->prepare($context->getRepresentations(), $result->getExecutedWrites());

					return $result;
				});
			}

			try {
				$attempt->publish($context, $stagedSync);
				$reconciliation->publish();
			} catch (Throwable $failure) {
				if ($result->getExecutedWrites() === []) {
					throw $failure;
				}
				$publicationFailure = new PostCommitPublicationException($result, $failure);
			}
		} finally {
			$context->endPendingFlush();
		}

		try {
			$afterCommit?->__invoke($result);
		} catch (Throwable $failure) {
			if ($publicationFailure === null) {
				throw $failure;
			}
		}

		try {
			$this->observer?->afterCommit($result, $label);
		} finally {
			if ($publicationFailure !== null) {
				throw $publicationFailure;
			}
		}

		return $result;
	}
}
