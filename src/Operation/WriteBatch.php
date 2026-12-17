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
use ON\Data\ORM\Session;
use ON\Data\ORM\SessionCheckpoint;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use Throwable;
use UnitEnum;

/** @internal A single session flush, potentially containing several independent roots. */
final class WriteBatch implements FlushPlanTransformerInterface
{
	/** @var array<string, array<string, list<RecordState>>> */
	private array $children = [];
	/** @var array<string, string> */
	private array $roots = [];
	/** @var array<string, FlushHooks> */
	private array $hooks = [];
	/** @var array<string, RecordState> */
	private array $records = [];
	/** @var array<string, OperationContext> */
	private array $contexts = [];
	/** @var array<string, array<string, mixed>> */
	private array $updates;
	private bool $committed = false;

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
	}

	/**
	 * @param Closure(): array<string, array<string, mixed>> $updates
	 * @param Closure(): FlushResult $flush
	 */
	public function run(Closure $updates, Closure $flush): FlushResult
	{
		if (! $this->requiresOperations()) {
			foreach ($this->session->getRelations()->getChanged() as $state) {
				if ($state instanceof ToOneRelationState) {
					$this->guardCreate($state);
				}
			}

			return $flush();
		}
		$this->updates = $updates();
		$this->collect();
		$next = $flush;
		foreach (array_reverse($this->contexts) as $hash => $context) {
			$next = fn (): FlushResult => $this->execution->behaviors->run($context, function () use ($context, $hash, $next): FlushResult {
				$this->prepare($hash, $context);

				return $next();
			});
		}

		$checkpoint = SessionCheckpoint::capture($this->session->getContext());

		try {
			return $next();
		} catch (Throwable $failure) {
			if (! $this->committed) {
				$checkpoint->restore();
				foreach (array_reverse($this->hooks) as $hooks) {
					$hooks->afterRollback($failure);
				}
			}

			throw $failure;
		}
	}

	private function requiresOperations(): bool
	{
		if ($this->execution->authorize || ! $this->scopes->isEmpty() || $this->permissions !== []) {
			return true;
		}
		foreach ($this->session->getRecords()->getAll() as $record) {
			if ($this->execution->appliesTo($record->getCollection()->getRegistry())) {
				return true;
			}
		}

		return false;
	}

	private function collect(): void
	{
		$nested = [];
		foreach ($this->session->getRelations()->getChanged() as $state) {
			$owner = $state->getOwner();
			$hash = $owner->getStateHash();
			$this->records[$hash] = $owner;
			$name = $state->getRelationName();
			$targets = $state instanceof ToManyRelationState ? $state->getAdded() : ($state instanceof ToOneRelationState ? [$state->getTarget()] : []);
			$this->children[$hash][$name] = [];
			foreach ($targets as $target) {
				if ($target !== null && $target->isNew()) {
					$this->children[$hash][$name][] = $target;
					$nested[$target->getStateHash()] = true;
				}
			}
		}
		foreach ($this->session->getRecords()->getAll() as $record) {
			$hash = $record->getStateHash();
			if (! $record->isClean() || isset($this->updates[$hash]) || isset($this->permissions[$hash])) {
				$this->records[$hash] = $record;
			}
		}
		// Start at owners. A disconnected cycle still needs its own authorized root.
		foreach (array_diff_key($this->records, $nested) + $this->records as $hash => $record) {
			if (isset($this->roots[$hash])) {
				continue;
			}
			$this->contexts[$hash] = $this->authorize($record, $hash);
		}
	}

	private function authorize(RecordState $record, string $root, ?OperationContext $parent = null, ?string $relation = null): OperationContext
	{
		$hash = $record->getStateHash();
		$this->roots[$hash] = $root;
		$action = $record->isRemoved() ? Action::Delete : ($record->isNew() ? Action::Create : Action::Update);
		$data = $record->isRemoved() ? [] : ($this->updates[$hash] ?? []) + $record->getDirtyValues();
		foreach ($this->children[$hash] ?? [] as $name => $targets) {
			$items = array_map(static fn (RecordState $child) => $child->getValues(), $targets);
			$data[$name] = $record->getCollection()->getRelation($name)->getCardinality()->isMany() ? $items : ($items[0] ?? null);
		}
		$permission = $this->permissions[$hash] ?? null;
		if ($permission !== null && ($data !== [] || $parent !== null || $this->execution->behaviors->operationFor($record->getCollection(), $permission) !== $action)) {
			throw AccessDeniedException::forUser($this->execution->user);
		}
		$context = new OperationContext($record->getCollection(), $action, $this->execution->user, $record->getKey(), $data, parent: $parent, relation: $relation, permission: $permission);
		$this->execution->authorize($context);
		foreach ($this->children[$hash] ?? [] as $name => $targets) {
			foreach ($targets as $child) {
				$id = $child->getStateHash();
				if (! isset($this->roots[$id])) {
					$childContext = $this->authorize($child, $root, $context, $name);
					$context->recordParents[$id] = $hash;
					$context->recordParents += $childContext->recordParents;
				}
			}
		}

		return $context;
	}

	private function prepare(string $hash, OperationContext $context): void
	{
		$collections = [];
		foreach ($this->roots as $id => $root) {
			if ($hash !== $root) {
				continue;
			}
			$collection = $this->records[$id]->getCollection();
			$collections[] = $collection;
			foreach (array_keys($this->children[$id] ?? []) as $name) {
				$relation = $collection->getRelation($name);
				$collections[] = $relation->getCollection();
				if ($relation instanceof MembershipCollectionsInterface) {
					array_push($collections, ...$relation->getMembershipCollections());
				}
			}
		}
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
			foreach (array_diff_key($context->data, $this->children[$hash] ?? []) as $field => $value) {
				if (! array_key_exists($field, $this->updates[$hash] ?? []) || $this->updates[$hash][$field] !== $value) {
					$this->records[$hash]->setValue($field, $value);
				}
			}
		}
		foreach ($this->session->getRelations()->getChanged() as $state) {
			if ($state instanceof ToOneRelationState && $state->getOwner() === $this->records[$hash]) {
				$this->guardCreate($state);
			}
		}
		$hooks = $this->hooks[$hash] = new FlushHooks($this->execution->behaviors, $plan);
		$hooks->beforeFlush($this->session, $collections);
		foreach ($this->session->getRecords()->getAll() as $record) {
			if (! $record->isClean()) {
				$this->roots[$record->getStateHash()] ??= $hash;
			}
		}
	}

	private function guardCreate(ToOneRelationState $state): void
	{
		$owner = $state->getOwner();
		$name = $state->getRelationName();
		$collection = $owner->getCollection();
		$relation = $collection->getRelation($name);
		if (! $state->isNestedCreate() || $owner->isNew() || ! $relation instanceof RequiresEmptyTarget) {
			return;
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

	public function transform(FlushDraft $draft): void
	{
		foreach (array_keys($draft->getWrites()) as $id) {
			if ($draft->has($id)) {
				$effect = $draft->get($id);
				$record = $effect->record;
				// Explicit relation edits can unlink or delete an otherwise clean child.
				if ($this->execution->authorize && $record?->isClean() && ! isset($this->contexts[$record->getStateHash()])) {
					$action = $effect->operation === RowEffectOperation::Delete ? Action::Delete : Action::Update;
					$this->execution->authorize(new OperationContext($effect->collection, $action, $this->execution->user, $record->getKey(), $effect->getValues()));
				}
				$this->hooksFor($record?->getStateHash(), $effect->relationOwnerHash)?->transformWrite($draft, $id);
			}
		}
		$this->transformer?->transform($draft);
		if ($this->execution->validateDraft) {
			$this->execution->validator?->validateDraft($draft);
		}
	}

	private function hooksFor(?string $hash, ?string $owner): ?FlushHooks
	{
		$root = $this->roots[$hash] ?? $this->roots[$owner] ?? array_key_first($this->hooks);

		return $this->hooks[$root] ?? null;
	}

	public function afterCommit(FlushResult $result): void
	{
		$this->committed = true;
		foreach ($this->hooks as $hooks) {
			$hooks->afterCommit($result, fn (?string $hash, ?string $owner): bool => $this->hooksFor($hash, $owner) === $hooks);
		}
	}
}
