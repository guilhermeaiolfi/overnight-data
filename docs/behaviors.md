# Built-in behaviors

The built-in behaviors in `ON\Data\Behavior` work with [sessions](orm/session.md#public-runtime). Sessions enable `FieldGenerators` and `InverseRelations` by default.

Registering a service with `BuiltinBehaviors::resolver()` makes it available for use. It does not enable the behavior. Declare other behaviors on the collection or via `Definitions::use()` before building the registry. Use the same service resolver at build time and when creating the runtime. The build can run offline. Supply a tenant resolver when running tenant-scoped operations.

## What happens during a flush

| Behavior | Fields and services | Contract |
|---|---|---|
| `FieldGenerators` | Fields with PHP generators | Generates missing insert values and recomputes configured fields on update. |
| `InverseRelations` | Matching key-based relations | Reports known changes on the other side to planning hooks without loading rows. |
| `Timestamps` | `created_at`, `updated_at`, `Clock` | Enrichment sets both on insert and only the update stamp on subsequent updates. |
| `Blameable` | `created_by`, `updated_by`, `ActorId` | Same rules for the actor. Guest IDs are nullable. The default field type is `int`. |
| `SoftDeletes` | `deleted_at` or configured `field`, `Clock` | Planning turns an ordinary delete into a timestamp update. The logical action remains delete. |
| `TenantScoped` | Indexed `tenant_id`, `TenantResolverInterface` | Requires a tenant, stamps inserts, applies a mandatory scope and verifies stored rows and tenant-owned references before commit. |
| `Slug` | `slug` or configured `field`, unique index | Generates normalized slugs from `from` fields. The optional `uniqueBy` field partitions the index and the search for collisions. |
| `Auditable` | Hidden `audit_logs` collection, `ActorId`, `Clock` | Writes one audit entry per command reporting affected rows. A bulk operation has no individual `record_id`. |

Creation stamps are server-owned. Updates that submit them are denied. Soft deletes and restores receive update stamps. Physical deletes skip the stamps. The slug generator waits for the initial enrichment round so it can see the tenant even if declared first.

## Field generation

Declare a PHP generator with `$field->generator(MyGenerator::class)`. An explicit non-null insert value wins. A generator that needs another field can implement [DependentFieldGeneratorInterface](../src/ORM/Behavior/DependentFieldGeneratorInterface.php) and return its logical name in `dependencies()`. For example, a label can depend on a slug produced by another behavior. If no hook can supply a required input, the flush fails before executing that command.

Trusted maintenance code can disable PHP generation with `$runtime->withoutBehaviors(FieldGenerators::class)`. Database defaults, identity values and trigger-generated fields still use the collection metadata for readback.

## Inverse relation observations

Moving a user from company 5 to company 6 through `$session->relation($user, 'company')->set(6)` changes one foreign key. When both collections declare matching relations, `InverseRelations` also reports an unlink on company 5's `users` relation and a link on company 6's. A `PlanHook::Plan` handler on companies receives a frozen `ChangeSet` with `Origin::Inferred` for each affected company.

Both relations must describe the same foreign key through a single unrestricted step with a loader that implements `MatchesByKeyInterface`. The behavior can identify a previous owner from a known record or a complete primary key. For a collective replacement it reports removals only for known members. It issues no queries.

Trusted code can disable this behavior with `$runtime->withoutBehaviors(InverseRelations::class)`. Calling `withoutBehaviors()` disables it along with all other behaviors. Relation writes, authorization and reconciliation still run. Application hooks can use [the same observation API](orm/session.md#observing-planned-relations) independently.

## Scopes and permissions

Call `$definitions->use(SoftDeletes::class)` before `build()` to enable soft deletion across the registry. This applies to every visible, non-generated collection in every session using that registry. Use `only:` or `except:` to narrow the selection, or call `$collection->use(SoftDeletes::class)` on a single collection.

For a renamed field, declare `$collection->field('deletedAt', 'datetime')->column('deleted_at')->nullable(true)` and use `$collection->use(SoftDeletes::class, ['field' => 'deletedAt'])`. The same logical field controls deletion, visibility and restoration.

Ordinary queries see live records. `SoftDeletes::trashed()`, `restore()` and `forceDelete()` require independent permissions on request runtimes. A restore targets a trashed row and checks the live scope after the update. Both write helpers return the boolean result of `flush()`. To include a restoration in a larger transaction, stage `$session->perform($articles, SoftDeletePermission::Restore, $key)` and flush the session once. Direct edits to the deletion field are denied. An unconverted physical delete generated by a relationship cannot inherit permission from the root.

Declare `TenantScoped` on both sides of tenant-owned references and on explicit junction collections. Runtime-only registrations skip schema generation and the reference index. The build indexes relation-owned foreign keys, including inverse declarations and keys with DDL constraints disabled. `withoutAuthorization()` keeps behaviors active. Disabling behaviors also disables their protections.

After all scheduled rounds, `TenantScoped` checks the last applicable write for each identity. It batches owner reads and groups references by target collection and referenced fields. Composite references match complete tuples. A nullable foreign key with a null component needs no target. A missing owner or a missing required target under the tenant filter vetoes the transaction. When a stored key differs in type or collation from its expected value, a targeted query lets the database decide equality. See the [tenant tests](../tests/Behavior/TenantScopedTest.php).

Tenant checks can add reads for each distinct written identity and its references. The checks run after all rounds so they see generated keys and trigger changes. Writes requiring final verification need a primary key. Collective updates must return the affected keys. When an individual delete affects exactly one row, its target key identifies the intentional removal even if the delete was prepared before an earlier bulk update. A collective delete in a mixed batch may need to return the deleted keys. ON\Database rejects unsupported requests for these results. Rollback of the full flush requires transactional storage.

## Slugs and auditing

Slug lookup includes hidden and soft-deleted rows. Reservations are local to one attempt. The database unique index protects concurrent writes. Generated references can partition inserts but cannot supply unresolved source text. Bulk edits of the source or partition are rejected because one value cannot represent every row.

`Slug` checks for `Normalizer`, `mb_strtolower()` and `mb_substr()` at build time when enabled. Install `ext-intl` and `ext-mbstring` or the polyfills listed in Composer's `suggest` section.

Set `failSilently` to `false` for mandatory audit writes. An insert into the audit table runs inside the flush transaction before commit and bypasses recursive behavior dispatch. A failure aborts the flush. The default is best effort after commit. A soft delete records `delete`, and explicit permissions record their case names such as `Restore` and `ForceDelete`. Audit entries contain no field history.

## Custom behaviors

If the public [lifecycle hooks](orm/session.md#when-hooks-run) can fully implement a feature, put it in a behavior outside the ORM core. When extracting an existing library feature, ship it as a built-in behavior and preserve how applications enable it. For example, `SoftDeletes` uses a planning hook to replace a delete with an update. The ORM authorizes and executes the command without needing a soft-delete branch.

Use `handle()` for read middleware. For writes, implement [WriteBehaviorInterface](../src/Behavior/WriteBehaviorInterface.php) and use `register()` to attach collection hooks once per flush attempt. Keep attempt state in those closures. Use the supplied actor for decisions. The runtime supplied to the hook installer is trusted and shares the connection. Its internal queries skip request policies and behaviors, so apply the relevant constraints explicitly. Scope-only behaviors can continue to use their existing API.

`BuiltinBehaviors::register()` can extend an existing `SimpleServiceResolver`. Explicit registrations take precedence. Provide custom `clock`, `actors` or `tenants` services when needed.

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
use ON\Database\Database;
use ON\Data\DataRuntime;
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

$services = BuiltinBehaviors::resolver(tenants: new AppTenantResolver());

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
$runtime = DataRuntime::fromDatabase(Database::fromPdo($pdo), services: $services);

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
$deleteSession->delete($deleteSession->identify($articles, 1));
$deleteSession->flush();

$trashedQuery = SoftDeletes::trashed($request, $articles);
$trashed = $trashedQuery->select($trashedQuery->field('id'), $trashedQuery->field('slug'))->fetchAll();
SoftDeletes::restore($request, $articles, 1);

$deleteAgain = $request->session();
$deleteAgain->delete($deleteAgain->identify($articles, 1));
$deleteAgain->flush();
SoftDeletes::forceDelete($request, $articles, 1);
```
