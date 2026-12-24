# Queries and writes with DataRuntime

> **Legacy reference.** This page describes the original session and its extensions. For the default session on this branch, see the [V2 runtime](orm/v2.md#public-runtime).

Use the same query and session API for trusted application work and external requests. Choose a runtime before constructing a query or a session.

| Runtime | Behaviors | Policies |
| --- | --- | --- |
| `$runtime` | Enabled | Trusted, checks skipped |
| `$runtime->forUser($actor)` | Enabled | Enforced for the actor |
| `$runtime->forUser(null)` | Enabled | Enforced for a guest |
| `$request->withoutAuthorization()` | Enabled, actor retained | Trusted, checks skipped |

These methods leave the original runtime unchanged. Always call `forUser($actor)` at the request boundary, including when authentication returned `null`. A missing policy denies access. Pass the same service resolver to `Definitions::build($services)` and `$runtime->withServices($services)` when handlers have dependencies.

## SQLite example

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
$runtime = (new SqlRuntimeFactory())->legacy($pdo);
$posts = $registry->getCollection('posts');
$user = (object) ['id' => 7];
$request = $runtime->withServices($services)->forUser($user);
$session = $request->legacySession();
$session->create(['title' => 'Hello'], $posts);
$result = $session->flush();
$id = $result->getExecutedWrites()[0]->getKey();

$post = $request->query($posts)->fetchOne($id);
var_export($post); // ['id' => 1, 'title' => 'Hello']
```

Keep the flush receipt internal. It can contain values that the caller cannot read. Fetch the record again through the request runtime before returning it. A denied action or explicit field throws `AccessDeniedException`. An authorized lookup outside the visible rows returns `null`.

## Reads

`fetchOne($key)` checks `Get`. `fetchAll()`, `fetchOne()` without a key, `count()` and `iterate()` check `List`. Wildcards expand to readable, visible fields. Aliasing a field or using it in a filter still requires access.

Root operation scopes and nested visibility scopes are planned separately, including self-relations and membership collections. Policy scopes are required and survive `withoutScope("*")`. A covered relation still checks the child policy for vetoes and field permissions.

### Page totals

`fetchWithCounts()` fetches rows and counts under one authorized list operation. Each named count runs a separate SQL statement without pagination. To omit request filters from a total, tag those conditions. Authorization still checks all requested fields and every count retains policy and behavior scopes.

```php
$query = $request->query($posts);
$query->whereTagged('request.search', x()->like($query->field('title'), 'Hello%'));
$page = $query->limit(20)->fetchWithCounts(['matched' => [], 'total' => ['request']]);
// $page['rows'], $page['counts']['matched'], $page['counts']['total']
```

## Writes

Stage [arrays or DTOs](orm/session-save-api.md#array-inputs) together. `sync()` admits and synchronizes data in memory. `flush()` checks all submitted roots and nested creates before middleware, applies write scopes, and persists the batch in one outermost transaction. A relationship-only edit still checks the owner.

Nested records create children. An ID can be an assigned primary key. To edit an existing child, check its membership and call `update()` with its identity, or edit a child loaded by a writable query. An occupied `HasOne` rejects a nested create even when the child is hidden. Custom inverse to-one relations can implement `RequiresEmptyTarget` to request the same check. Enforce uniqueness in the database to protect concurrent inserts.

For intentional replacement, load the current relationship into a writable session. Stage the new DTO and use the relation editor. An exclusive relationship deletes the old child. A nullable, non-exclusive relationship clears its foreign key.

```php
$session = $request->legacySession();
$query = $request->query($users);
$query->relation('profile')->select('id');
$owner = $query->to(stdClass::class)->writable($session)->fetchOne($userId);
if ($owner !== null) {
    $session->create($newProfile, $profileSchema);
    $session->relation($owner, 'profile')->set($newProfile);
    $session->flush();
}
```

## Behaviors and validation

Collection and registry behaviors run on trusted operations too. For a maintenance import that must preserve stored values, a trusted runtime can call `withoutBehaviors(TimestampBehavior::class)` or `withoutBehaviors()` for all handlers. Disabling handlers also disables their scopes and guards. Request runtimes reject that switch, and `forUser()` restores all handlers. Build-time definition changes remain in place.

To use a behavior-defined permission, call `$request->query($posts, permission: PostPermission::ViewInactive)` or stage `$session->perform($posts, PostPermission::Activate, $key)` and flush. A behavior must claim the permission and provide the update data.

A flush plans scalar DTO sync once, so authorization and middleware observe a consolidated `ChangeSet` for both array and DTO inputs without re-reading DTOs or mutating live records before root authorization. After middleware runs, staged sync and normalized scalar values are applied to live records for `beforeFlush()`, companion intents are admitted, and one final immutable `ChangeSet` is captured for compilation; suppressed writes and rollbacks restore live record state cleanly. Each root has its own `handle()` call. `transform()` runs per planned write, `beforeCommit()` runs per applied write inside the transaction after generated keys resolve and before `WriteValidatorInterface`, and `afterCommit()` runs per applied write after commit, each with the owning operation’s context.

Roots in the same flush share handler instances and an opaque object in `$context->flushId`. Use it as a `WeakMap` key for batch-local state. Reads and standalone permission checks have a null flush ID. Each participating handler receives `beforeFlush()` once and uses its first participating context for batch callbacks. `afterFlushCommit()` receives the full result even when a transformer removes every write, so handlers can release staged resources. On failure, `afterFlushRollback()` runs in reverse order for handlers that started. Reentrant queries have their own context.

`withValidator($validator)` accepts `ON\Data\Operation\WriteValidatorInterface` and validates final receipts inside the transaction. Set `validateDraft: true` to also check the transformed draft before SQL. Exceptions after commit propagate without running rollback cleanup.

### Runtime-only behavior registration

To attach a `RegistryBehavior` or collection `Behavior` after `Definitions::build()` without mutating the sealed `Registry`, share a `BehaviorResolver` with `DataRuntime`:

```php
$behaviors = new BehaviorResolver($services);
$runtime = $runtime->withServices($services)->withBehaviors($behaviors);

// Registrations apply to $runtime and every derived runtime (forUser(), withValidator(),
// withoutAuthorization(), withServices()), including runtimes created before registration
// and registries with no compiled behaviors.
$behaviors->registerForRegistry(AuditAddon::class);
$behaviors->registerForCollection('posts', ExtraScopeBehavior::class);
```

The runtime uses services from the current behavior resolver unless you supply services explicitly in the runtime constructor or through `withServices()`. Replacing the resolver preserves that explicit choice.

You can also register directly on `$runtime->getBehaviors()`. Derived runtimes keep independent disabled-handler lists (`withoutBehaviors()`) and per-operation handler instances, while `forUser()` re-enables all compiled and runtime-only handlers. Runtime-only registrations skip build-time schema hooks (`define()` / `validate()`).
