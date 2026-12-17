# Repository Execution Layer

`ON\Data\Repository` provides a standalone, framework-free execution layer over a sealed `Registry` and `DataRuntime`. It coordinates `PolicyGate`, `BehaviorResolver`, source-aware `QueryScopePlanner`, `WriteGraph`, `FlushHooks`, and optional `WriteValidatorInterface` hooks as described in [`read-write.md`](./read-write.md).

## Components

| Class | Role |
|---|---|
| `RepositoryManager` | High-level CRUD facade (`list`, `get`, `reload`, `create`, `update`, `delete`, `perform`, `withoutAuthorization`) plus `RepositoryManager::fromRuntime()`. |
| `CollectionReader` | Shared read runner (`PolicyGate` → `AuthorizedSelection` → `BehaviorResolver::run()` → `QueryScopePlanner` → scoped `SelectQuery`) and `reload()` for authorized post-write rereads. |
| `CollectionWriter` | Shared write runner (`PolicyGate` → pre-handle authorized snapshot → `BehaviorResolver::run()` → `Session::flush()` with `FlushHooks`, optional draft validation, and optional `beforeCommit` receipt validation). |
| `AuthorizedSelection` | Recursively authorizes requested fields/relations, expands `*` against visible + readable fields, selects PK correlation keys internally, and strips internal keys on export. |
| `QueryScopePlanner` | Builds source-aware `ScopeContext`s separating root (`operationScope()`) from nested/self-relation (`scope()`) predicates, including joins, separate queries, and correlated `EXISTS` filters. |
| `WriteGraph` | Stages root and create-only nested records onto a `Session`, discovers touched collections (including junction/membership collections), and prepares relation-owned baselines for existing owners. |
| `WriteScopePlan` | Pairs the operation with the scope context used to query the owner and guard writes, including records staged by `beforeFlush()`. |
| `FlushHooks` | Dispatches registry and collection `beforeFlush`, non-recursive `transform` (plus write-time scope `WHERE` guards), `beforeCommit`, `afterCommit`/`afterFlushCommit`, and reverse-order `afterFlushRollback` using the explicit root `OperationContext`. |
| `WriteValidatorInterface` | Optional data-layer validation contract (`validateDraft(FlushDraft)` and `validateFlushResult(FlushResult)`). |

## Standalone Example

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use ON\Data\Behavior\Behavior;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\Data\Repository\RepositoryManager;
use ON\Data\Support\SimpleServiceResolver;

final class PostPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return $context->user !== null;
	}

	public function create(OperationContext $context): bool
	{
		return $context->user !== null;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['id', 'title'];
	}

	public function writableFields(OperationContext $context): array
	{
		return ['title'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('owner', static fn (FieldSourceInterface $s) => x()->eq($s->field('owner_id'), $user?->id));
	}
}

final class ActiveBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Insert) {
			$draft->replace($id, $effect->withValues([
				'owner_id' => $context->user->id,
				'active' => 1,
			]));
		}
	}
}

$services = new SimpleServiceResolver();

$definitions = new Definitions();
$definitions->collection('posts')
	->policy(PostPolicy::class)
	->use(ActiveBehavior::class)
	->primaryKey('id')
	->field('id', 'int')->autoIncrement(true)->end()
	->field('title', 'string')->end()
	->field('owner_id', 'int')->end()
	->field('active', 'int')->default(1)->end();

// Build once with the same service resolver used at runtime.
$registry = $definitions->build($services);
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, owner_id INTEGER, active INTEGER)');
$runtime = (new SqlRuntimeFactory())->create($pdo);
$repository = RepositoryManager::fromRuntime($registry, $runtime, $services);

$user = (object) ['id' => 7];
$result = $repository->create('posts', ['title' => 'Hello'], $user);
$id = $result->getExecutedWrites()[0]->getKey();

$post = $repository->reload('posts', $id, ['id', 'title'], $user);
var_export($post); // ['id' => 1, 'title' => 'Hello']
```

The example requires PDO SQLite. Treat `FlushResult` as an internal receipt. It may include values that the caller cannot read. Return `reload()` to a client instead. It checks `Get` permission and visibility again and returns `null` when either check fails.

For trusted application work, `withoutAuthorization()` returns a separate manager that skips policy checks while keeping behavior guards and validation. The original manager continues to enforce policies.

For built-in collection behaviors (`Timestamps`, `Blameable`, `SoftDeletes`, `TenantScoped`, `Slug`, `Auditable`) and standalone `BuiltinBehaviors` service wiring, see [`behaviors.md`](./behaviors.md).

## Key Invariants

### Explicit Operation Identity and Handler Stability

- Caller identity is passed explicitly per operation (`$user = null` denotes a guest); there is no ambient/global user or implicit active context.
- Every behavior lookup (`BehaviorResolver::forRegistry()` / `forCollection()`) across `handle()`, `QueryScopePlanner`, `beforeFlush()`, `transform()`, `beforeCommit()`, `afterCommit()`, `afterFlushCommit()`, and `afterFlushRollback()` receives the exact same root `OperationContext`, keeping transient-factory handler instances stable for the whole operation (including nested writes) while isolating separate or re-entrant operations.
- Operations always use the original sealed `Registry` and `CollectionInterface` object identities.

### Source-Aware Scope Planning

`QueryScopePlanner::plan()` returns a `ScopeContext` that separates root scopes (`operationScope()`) from nested collection scopes (`scope()`).

- Root `SelectQuery` uses root scopes (base scopes + behavior `operationScope()` + policy `scope()`).
- Joins, separate-query relation loads (`SelectQuery::related()`), correlated `EXISTS` filters (`SelectQuery::relatedQuery()`), and nested subqueries use nested scopes (base scopes + behavior `scope()` + policy `scope()`).
- Different predicates that share the **same scope name** stay distinct even for standard CRUD actions (`Action::List`, `Action::Get`).
- Base scopes, `required: true` scopes, and `restrictsMembership` flags are preserved on both sides.
- Write scope planning (`QueryScopePlanner::planForWrite()`) discovers all nested target collections and `MembershipCollectionsInterface` junction collections via `WriteGraph::touchedCollections()`.

When using `CollectionReader::run()`, pass collections used only by filters or ordering through `additionalCollections`. Include the relation?s membership collections with `WriteGraph::collectionsForRelation($relation)`. Adapters must independently authorize client-supplied filter fields.

For custom writes, create the plan inside `CollectionWriter::run()` after middleware has prepared the data. Query the owner with `$runtime->withScopeContext($plan->scopes)`. Pass the same plan to the writer.

```php
$plan = $repository->getScopePlanner()->planForWrite($runtime->getScopeContext(), $context);
// Stage records in the session using the same registry and operation.
$result = $repository->getWriter()->flush($session, $plan, validateDraft: true);
```

If `beforeFlush()` stages an update or delete outside the input graph, the plan resolves that collection?s ordinary predicates on demand. Inserts have no `WHERE` clause. Enforce insert constraints in behavior transforms or validation.

### Relation-Owned Baseline Preparation

Generic repository code does not branch on concrete relation classes:

- Relation persistence planners that need an authoritative existing-owner baseline implement `ON\Data\ORM\Relation\Persistence\BaselineRequiredPlannerInterface` (implemented by `HasOnePersistencePlanner`).
- `RepositoryManager::update()` loads authoritative (unrestricted) baselines through the session?s writable query path before staging create-only nested relations, rejecting occupied slots (even if the existing occupant is hidden by a policy or behavior scope).
- `WriteGraph` uses the ORM?s relation load knowledge. If a restricted query returns no matching child, the baseline remains unknown and staging fails with `StateException`.

### Validation Hooks and Limitations

- `ON\Data` ships no built-in validation engine or HTTP error types.
- `WriteValidatorInterface` is optional (`null` by default).
- Registry and collection behaviors receive `beforeCommit(ExecutedWrite, OperationContext, array)` for each applied write before the optional receipt validator. Throwing here rolls back the transaction.
- `RepositoryManager` keeps a receipt-only default (`validateDraft: false`), invoking `validateFlushResult(FlushResult)` inside `Session::flush()`'s `beforeCommit` callback after generated keys and foreign keys resolve (so failures roll back the entire flush transaction).
- Adapters such as REST or GraphQL can call `CollectionWriter::flush(..., validateDraft: true, validator: $validator)` to run early `validateDraft(FlushDraft)` after behavior transforms and before SQL executes, followed by `validateFlushResult(FlushResult)` in `beforeCommit`.

### Transaction and Post-Commit Failure Semantics

- Every repository write executes in one outermost `Session::flush()` transaction returning `FlushResult`.
- Draft effects appended during `Behavior::transform()` are non-recursive (initial draft write IDs are snapshotted before transforming).
- Behavior commit hooks run before the observer. Post-commit `FlushObserverInterface` failures (including `afterCommit()` and `endFlush()`) never trigger `afterFlushRollback()` cleanup for already-committed artifacts.
- When a pre-commit or in-transaction failure occurs, `FlushExecutor` preserves the primary exception even if `observer::endFlush()` also throws, and `FlushHooks::afterRollback()` runs in reverse order with that primary exception.

### Current Limitations

- Nested input in `WriteGraph` is create-only; existing child identities are never inferred from nested input fields.
- `RepositoryManager` does not provide query-parameter parsing, pagination/sorting DSLs, or HTTP/GraphQL error translation; those belong to transport adapters built on `CollectionReader`, `CollectionWriter`, and `QueryScopePlanner`.
