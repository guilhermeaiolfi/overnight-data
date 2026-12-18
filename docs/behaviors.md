# Built-in Behaviors

`ON\Data\Behavior` ships six framework-free, standalone collection behaviors and a service wiring helper (`BuiltinBehaviors`) that compose with `Definitions::build()` and `ON\Data\DataRuntime` / `ON\Data\ORM\Session` without any runtime Composer dependencies or generic DI container magic.

## Overview

| Behavior | Schema additions (`define()`) | Runtime behavior | Dependencies |
|---|---|---|---|
| `Timestamps` | `created_at`, `updated_at` (`datetime`) | Stamps both on insert, stamps `updated_at` on update, rejects caller edits to `created_at` (`AccessDeniedException`), skips hard deletes. | `Clock` |
| `Blameable` | `created_by`, `updated_by` (nullable, default `int`, configurable via `type`) | Stamps actor IDs via `ActorId::resolve($user)` (guests resolve to `null`), rejects caller edits to `created_by`, skips hard deletes. | `ActorId` |
| `SoftDeletes` | `deleted_at` (nullable `datetime`) | Scopes reads/writes to live rows (`deleted_at IS NULL`), turns ordinary deletes into `Update` with `removesRecord: true`, guards `deleted_at`, and owns `SoftDeletePermission::{ViewTrashed, Restore, ForceDelete}` with `SoftDeletes::trashed($runtime, $collection)`, `restore($runtime, $collection, $key)`, and `forceDelete($runtime, $collection, $key)`. | `Clock` |
| `TenantScoped` | `tenant_id` (indexed, default `int`, configurable via `type`) | Adds a `required: true` tenant scope, stamps `tenant_id` on insert, rejects missing/empty/forged `tenant_id`, and validates all relation-owned `ForeignKeySpec` references (direct, inverse, self-relations, composite keys, M2M junctions, custom relations, and `ValueRef` writes) against the active tenant. | `TenantResolverInterface`, `DataRuntimeProvider` |
| `Slug` | `slug` (or custom `field`, `string(191)`) + unique index (`[field]` or `[uniqueBy, field]`) | Generates Unicode-normalized, collision-safe slugs across DB rows (including policy/soft-delete hidden rows) and same-draft writes; rejects caller edits to the slug field. Validates `from` and `uniqueBy` fields in `validate()` after generated foreign keys. | `DataRuntimeProvider` + `Normalizer` & `mb_strtolower`/`mb_substr` (only when enabled) |
| `Auditable` | Hidden `audit_logs` collection (`id`, `collection`, `record_id`, `action`, `actor_id`, `created_at`) | `failSilently: false` appends a non-recursive `audit_logs` insert in the same flush transaction (`after: [$id]`); `failSilently: true` (default) writes best-effort in `afterCommit()` outside the transaction and swallows audit failures. Records custom root permission names (e.g. `Restore`, `ForceDelete`). | `DataRuntimeProvider`, `ActorId`, `Clock` |

## Standalone Service Composition & Offline Builds

Use `BuiltinBehaviors::resolver()` (or `BuiltinBehaviors::register()` on an existing `SimpleServiceResolver`) to wire the built-in behaviors explicitly without adding reflection autowiring to `SimpleServiceResolver` or hardcoding built-ins into `DataRuntime`:

- **Offline `Definitions::build()`:** Call `$definitions->build(BuiltinBehaviors::resolver())` with no database connection or `TenantResolverInterface`, or pass a lazy closure for `runtime:` — `DataRuntimeProvider` defers opening the database until a runtime behavior actually needs it.
- **Explicit overrides:** Pass custom `clock:`, `actors:`, `tenants:`, or `runtime:` arguments, or override any service/behavior class in `services:` (or via `$services->instance(...)` / `$services->factory(...)`). `BuiltinBehaviors::register()` never overwrites explicit behavior registrations already present on the resolver.

## Tenant isolation

Declare `TenantScoped` on both collections through `Definitions` before building the registry. Include explicit junction collections that own tenant-specific links. Runtime-only registrations skip schema generation and the reference index. The build indexes relation-owned foreign keys, including inverse declarations and keys with DDL constraints disabled.

Use the same runtime connection for `DataRuntime` and the behavior. Internal checks by `TenantScoped` and `Slug` run with `withoutAuthorization()->withoutBehaviors()` on the same connection (avoiding recursive behavior execution) while applying explicit tenant or partition filters. After SQL executes, `beforeCommit()` checks each applied write against the active tenant using its owning operation context, including generated keys and foreign keys changed by later transforms, prior to `WriteValidatorInterface`. A failed check rolls back the entire flush. The database may reject an invalid foreign key earlier when constraints are enabled.

## Ordering Recommendations

Collection behaviors execute in registration order. When combining multiple built-ins:

1. `TenantScoped` — stamps `tenant_id` first so downstream behaviors (like `Slug` with `uniqueBy: 'tenant_id'`) see concrete tenant IDs.
2. `SoftDeletes` — converts `Delete` into a `deleted_at` `Update` (`removesRecord: true`) so `Timestamps` and `Blameable` stamp `updated_at` / `updated_by` on soft-deletes.
3. `Timestamps` and `Blameable` — stamp timestamps and actor IDs.
4. `Slug` — generates slugs after partition fields are populated.
5. `Auditable` — observes the finalized row effect (`removesRecord: true` logs `'delete'`, root custom permissions log their enum case name).

## Slug sources and optional extensions

The `from` fields must be available before SQL execution. An unresolved generated key can partition slugs via `uniqueBy`, but using it as source text raises an exception. Keep the unique index in the database to enforce uniqueness across concurrent transactions.


`ON\Data` keeps zero runtime Composer dependencies. `Slug` checks for `Normalizer` and `mb_strtolower()` / `mb_substr()` during `Definitions::build()` **only** when `Slug` is attached to a collection, failing with a descriptive `RuntimeException` if absent. Both native extensions (`ext-intl`, `ext-mbstring`) and pure-PHP polyfills (`symfony/polyfill-intl-normalizer`, `symfony/polyfill-mbstring`) are supported and documented in `composer.json`'s `suggest` section.

## Runnable Standalone Example

```php
<?php

declare(strict_types=1);

require 'vendor/autoload.php';

use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Behavior\Timestamps;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;

final readonly class AppUser
{
	public function __construct(
		private int $id,
		public int $tenantId,
		public bool $isAdmin = false,
	) {
	}

	public function getId(): int
	{
		return $this->id;
	}
}

final class AppTenantResolver implements TenantResolverInterface
{
	public function resolve(mixed $user): int|string|null
	{
		return $user instanceof AppUser ? $user->tenantId : null;
	}
}

final class ArticlePolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		if (! $context->user instanceof AppUser) {
			return false;
		}
		if ($context->permission instanceof SoftDeletePermission) {
			return $context->user->isAdmin;
		}

		return true;
	}
}

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE articles (
	id INTEGER PRIMARY KEY AUTOINCREMENT,
	title TEXT NOT NULL,
	tenant_id INTEGER NOT NULL,
	deleted_at TEXT NULL,
	created_at TEXT NOT NULL,
	updated_at TEXT NOT NULL,
	created_by INTEGER NULL,
	updated_by INTEGER NULL,
	slug TEXT NOT NULL,
	UNIQUE (tenant_id, slug)
)');
$pdo->exec('CREATE TABLE audit_logs (
	id INTEGER PRIMARY KEY AUTOINCREMENT,
	collection TEXT NOT NULL,
	record_id TEXT NULL,
	action TEXT NOT NULL,
	actor_id TEXT NULL,
	created_at TEXT NOT NULL
)');

// Lazy runtime factory keeps Definitions::build() completely offline.
$services = BuiltinBehaviors::resolver(
	runtime: static fn (): DataRuntime => (new SqlRuntimeFactory())->create($pdo),
	tenants: new AppTenantResolver(),
);

$definitions = new Definitions();
$definitions->collection('articles')
	->policy(ArticlePolicy::class)
	->primaryKey('id')
	->field('id', 'int')->autoIncrement(true)->end()
	->field('title', 'string')->end();

$definitions->use(TenantScoped::class);
$definitions->use(SoftDeletes::class);
$definitions->use(Timestamps::class);
$definitions->use(Blameable::class);
$definitions->use(Slug::class, ['uniqueBy' => 'tenant_id']);
$definitions->use(Auditable::class, ['failSilently' => false]);

$registry = $definitions->build($services);
$articles = $registry->getCollection('articles');
$runtime = $services->resolve(DataRuntimeProvider::class)->get()->withServices($services);

$admin = new AppUser(id: 7, tenantId: 1, isAdmin: true);
$request = $runtime->forUser($admin);

$session = $request->session();
$session->create(['title' => 'Olá, Mundo!'], $articles);
$session->flush();

$query = $request->query($articles);
$article = $query->select(
	$query->field('id'),
	$query->field('title'),
	$query->field('slug'),
	$query->field('tenant_id'),
	$query->field('created_by'),
)->fetchOne(1);
// ['id' => 1, 'title' => 'Olá, Mundo!', 'slug' => 'ola-mundo', 'tenant_id' => 1, 'created_by' => 7]

$deleteSession = $request->session();
$deleteSession->remove($deleteSession->identify($articles, 1));
$deleteSession->flush();

$trashedQuery = SoftDeletes::trashed($request, $articles);
$trashed = $trashedQuery->select($trashedQuery->field('id'), $trashedQuery->field('slug'))->fetchAll();
SoftDeletes::restore($request, $articles, 1);

$deleteAgain = $request->session();
$deleteAgain->remove($deleteAgain->identify($articles, 1));
$deleteAgain->flush();
SoftDeletes::forceDelete($request, $articles, 1);
```
