<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RequiresEmptyTarget;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\StagedSync;
use ON\Data\ORM\Session;
use ON\Data\ORM\SessionCheckpoint;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use stdClass;
use Throwable;
use UnitEnum;

/** @internal A single session flush, potentially containing several independent roots. */
final class WriteBatch implements FlushPlanTransformerInterface
{
	/** @var array<string, WriteScopePlan> Root and child hashes point to the same operation. */
	private array $plans = [];
	private readonly FlushHooks $hooks;
	private readonly object $flushId;
	private bool $committed = false;
	private readonly MemberWriteBatch $members;
	/** @var array<string, OperationContext> */
	private array $contexts = [];
	/** @var array<string, array{RecordState, OperationContext, list<CollectionInterface>}> */
	private array $memberOperations = [];

	/**
	 * @param (Closure(CollectionInterface, ?ScopeContext): SelectQuery)|null $queryFactory
	 * @param array<string, UnitEnum> $permissions
	 */
	public function __construct(
		private readonly Session $session,
		private readonly Execution $execution,
		private readonly ScopeContext $scopes,
		private readonly ?Closure $queryFactory,
		private readonly array $permissions,
		private readonly ?FlushPlanTransformerInterface $transformer,
	) {
		$this->members = new MemberWriteBatch($session);
		$this->flushId = new stdClass();
		$this->hooks = new FlushHooks($execution->behaviors);
	}

	/**
	 * @param Closure(StagedSync, ?Closure=): FlushResult $execute
	 * @param Closure(): void $admit
	 */
	public function run(StagedSync $sync, Closure $execute, Closure $admit): FlushResult
	{
		if (! $this->requiresOperations()) {
			$this->guardCreates();

			return $execute($sync);
		}

		$checkpoint = SessionCheckpoint::capture($this->session->getContext());

		try {
			$staged = $sync->stageForFlush();
			$operations = $this->operations();
			$next = function () use ($admit, $execute, $staged): FlushResult {
				$this->hooks->beforeFlush($this->session);
				$admit(); // Only pending companion intents created by hooks.
				$this->guardCreates();

				return $execute($staged, $this->beforeCommit(...));
			};
			foreach (array_reverse($operations) as [$record, $context, $collections]) {
				$next = fn (): FlushResult => $this->execution->behaviors->run($context, function () use ($record, $context, $collections, $next): FlushResult {
					$this->prepare($record, $context, $collections);

					return $next();
				});
			}

			return $next();
		} catch (Throwable $failure) {
			if (! $this->committed) {
				$checkpoint->restore();
				$this->hooks->afterRollback($failure);
			}

			throw $failure;
		}
	}

	private function requiresOperations(): bool
	{
		if (! $this->members->isEmpty() || $this->execution->authorize || ! $this->scopes->isEmpty() || $this->permissions !== []) {
			return true;
		}
		foreach ($this->session->getRecords()->getAll() as $record) {
			if ($this->execution->appliesTo($record->getCollection()->getRegistry())) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Index changed links and explicitly related writes. Values and lifecycle come from the session.
	 * Authorize every root before entering the first middleware handler.
	 *
	 * @return list<array{RecordState, OperationContext, list<CollectionInterface>}>
	 */
	private function operations(): array
	{
		$relations = $this->session->getRelations();
		$links = $this->members->stage();
		foreach ($relations->getChanged() as $state) {
			$owner = $state->getOwner()->getStateHash();
			$targets = $state instanceof ToManyRelationState ? $state->getAdded() : ($state instanceof ToOneRelationState ? [$state->getTarget()] : []);
			$name = $state->getRelationName();
			$links[$owner][$name] ??= [];
			foreach ($targets as $target) {
				if ($target !== null && $target->isNew()) {
					$links[$owner][$name][$target->getStateHash()] = $target;
				}
			}
		}

		$nested = [];
		foreach ($links as $byRelation) {
			foreach ($byRelation as $targets) {
				$nested += $targets;
			}
		}

		$roots = $operations = $seen = [];
		foreach ($this->session->getRecords()->getAll() as $record) {
			$hash = $record->getStateHash();
			if (! isset($nested[$hash]) && (! $record->isClean() || isset($links[$hash]) || isset($this->permissions[$hash]))) {
				$roots[$hash] = $record;
			}
		}
		// Visit owners first. A disconnected cycle still needs an authorized root.
		foreach ($roots + $nested as $hash => $record) {
			if (isset($seen[$hash])) {
				continue;
			}
			$collections = [$record->getCollection()];
			$context = $this->authorize($record, $links, $seen, $collections);
			if (isset($first)) {
				$this->execution->behaviors->shareHandlers($first, $context);
			}
			$first ??= $context;
			$operations[] = [$record, $context, $collections];
		}

		foreach ($this->memberOperations as [$record, $context, $collections]) {
			$this->execution->behaviors->shareHandlers($operations[0][1], $context);
			$operations[] = [$record, $context, $collections];
		}

		return $operations;
	}

	/**
	 * @param array<string, array<string, array<string, RecordState>>> $links
	 * @param array<string, true> $seen
	 * @param list<CollectionInterface> $collections
	 * @param array<string, true> $ancestors
	 */
	private function authorize(RecordState $record, array $links, array &$seen, array &$collections, ?OperationContext $parent = null, ?string $relation = null, array $ancestors = []): OperationContext
	{
		$hash = $record->getStateHash();
		$seen[$hash] = true;
		$ancestors[$hash] = true;
		$action = $record->isRemoved() ? Action::Delete : ($record->isNew() ? Action::Create : Action::Update);
		$data = $record->isRemoved() ? [] : $record->getDirtyValues();
		foreach ($links[$hash] ?? [] as $name => $targets) {
			$definition = $record->getCollection()->getRelation($name);
			$collections[] = $definition->getCollection();
			if ($definition instanceof MembershipCollectionsInterface) {
				array_push($collections, ...$definition->getMembershipCollections());
			}
			$items = array_map(static fn (RecordState $child) => $child->isNew() ? $child->getValues() : $child->getDirtyValues(), array_values($targets));
			$data[$name] = $definition->getCardinality()->isMany() ? $items : ($items[0] ?? null);
		}
		$permission = $this->permissions[$hash] ?? null;
		if ($permission !== null && ($data !== [] || $parent !== null || $this->execution->behaviors->operationFor($record->getCollection(), $permission) !== $action)) {
			throw AccessDeniedException::forUser($this->execution->user);
		}
		$context = new OperationContext($record->getCollection(), $action, $this->execution->user, $record->getKey(), $data, parent: $parent, relation: $relation, permission: $permission, flushId: $this->flushId);
		$this->execution->authorize($context);
		$this->contexts[$hash] ??= $context;
		foreach ($links[$hash] ?? [] as $name => $targets) {
			foreach ($targets as $child) {
				$id = $child->getStateHash();
				// Check a shared child through each submitted path, stopping only at cycles.
				if (! isset($ancestors[$id])) {
					$childCollections = [$child->getCollection()];
					$childContext = $this->authorize($child, $links, $seen, $childCollections, $context, $name, $ancestors);
					array_push($collections, ...$childCollections);
					$context->recordParents[$id] = $hash;
					$context->recordParents += $childContext->recordParents;
				}
			}
		}

		if ($parent !== null && ! $record->isNew()) {
			// Check each path, but run an existing row's update middleware only once.
			$this->memberOperations[$hash] ??= [$record, $context, $collections];
		}

		return $context;
	}

	/** @param list<CollectionInterface> $collections */
	private function prepare(RecordState $record, OperationContext $context, array $collections): void
	{
		$plan = $this->execution->planner->planForWrite($this->scopes, $context, $this->execution->authorize, $collections);
		$collection = $context->collection;
		if ($context->key !== null && ($this->execution->authorize || $plan->scopes->activeForRoot($collection) !== [])) {
			// Relation-only edits may emit no SQL for the owner.
			if ($this->queryFactory === null) {
				throw new StateException("A scoped owner check requires a query executor.");
			}
			$query = ($this->queryFactory)($collection, $plan->scopes);
			$query->select(...array_map($query->field(...), $collection->getPrimaryKey()));
			if ($query->fetchOne($context->key) === null) {
				throw AccessDeniedException::forUser($context->user);
			}
		}
		if ($context->permission !== $context->operation && $context->operation === Action::Update && $context->data === []) {
			throw new LogicException("Behavior permission '{$context->permission->name}' must supply write data.");
		}
		if ($context->operation !== Action::Delete) {
			$record->setValues(array_filter($context->data, $collection->hasField(...), ARRAY_FILTER_USE_KEY));
		}
		$this->plans[$record->getStateHash()] = $plan;
		foreach ($context->recordParents as $child => $_) {
			$this->plans[$child] ??= $plan;
		}
		$this->hooks->register($context, $collections);
	}

	private function guardCreates(): void
	{
		foreach ($this->session->getRelations()->getChanged() as $state) {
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
			if (! $state->isBaselineKnown() && $this->queryFactory !== null && $owner->hasKey()) {
				// A filtered absence cannot prove vacancy. Probe keys only and never
				// attach an invisible child to the caller's session.
				$query = ($this->queryFactory)($collection, null);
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

	public function transform(FlushDraft $draft): void
	{
		foreach (array_keys($draft->getWrites()) as $id) {
			if (! $draft->has($id)) {
				continue;
			}
			$this->members->guard($draft, $id);
			$effect = $draft->get($id);
			$record = $effect->record;
			// Explicit relation edits can unlink or delete an otherwise clean child.
			if ($this->execution->authorize && $record?->isClean() && ! isset($this->plans[$record->getStateHash()])) {
				$action = $effect->operation === RowEffectOperation::Delete ? Action::Delete : Action::Update;
				$origins = $draft->getRelationOrigins($id);
				if ($origins === []) {
					$this->execution->authorize(new OperationContext($effect->collection, $action, $this->execution->user, $record->getKey(), $effect->getValues(), flushId: $this->flushId));
				}
				foreach ($origins as $origin) {
					$parent = $this->contexts[$origin->getOwner()->getStateHash()] ?? null;
					$this->execution->authorize(new OperationContext($effect->collection, $action, $this->execution->user, $record->getKey(), $effect->getValues(), parent: $parent, relation: $origin->getRelationName(), flushId: $this->flushId));
				}
			}
			$plan = $this->planFor($record?->getStateHash(), $effect->relationOwnerHash);
			if ($plan === null) {
				continue;
			}
			if ($effect->operation !== RowEffectOperation::Insert) {
				foreach ($plan->forEffect($effect) as $scope) {
					$effect = $effect->where($scope->condition($effect->getFieldSource()));
					$draft->replace($id, $effect);
				}
			}
			$this->hooks->transformWrite($draft, $id, $plan->context);
		}
		$this->transformer?->transform($draft);
		if ($this->execution->validateDraft) {
			$this->execution->validator?->validateDraft($draft);
		}
	}

	private function planFor(?string $hash, ?string $owner): ?WriteScopePlan
	{
		if ($hash !== null && isset($this->plans[$hash])) {
			return $this->plans[$hash];
		}
		if ($owner !== null && isset($this->plans[$owner])) {
			return $this->plans[$owner];
		}
		$first = array_key_first($this->plans);

		return $first === null ? null : $this->plans[$first];
	}

	public function beforeCommit(FlushResult $result): void
	{
		foreach ($result->getExecutedWrites() as $write) {
			$plan = $this->planFor($write->record?->getStateHash(), $write->relationOwnerHash);
			if ($plan !== null && $write->wasApplied()) {
				$this->hooks->beforeWrite($write, $plan->context);
			}
		}
	}

	public function afterCommit(FlushResult $result): void
	{
		$this->committed = true;
		$this->members->committed();
		foreach ($result->getExecutedWrites() as $write) {
			$plan = $this->planFor($write->record?->getStateHash(), $write->relationOwnerHash);
			if ($plan !== null && $write->wasApplied()) {
				$this->hooks->afterWrite($write, $plan->context);
			}
		}
		$this->hooks->afterCommit($result);
	}
}
