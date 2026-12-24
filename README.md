# Overnight Data

`ON\Data` is a standalone PHP data-layer library focused on metadata definitions, value conversion, mapping, database-independent read-query modeling, relation loading, and ORM persistence.

ON\Data runs independently of the Overnight framework. V2 requires PHP 8.3+, PDO and [ON\Database](https://github.com/guilhermeaiolfi/overnight-database). Install the PDO driver for your database. See the [V2 migration guide](docs/orm/v2.md) for Composer setup, the two session paths during migration and their test coverage.

## Stability

This package does **not** offer a SemVer compatibility promise. Version tags identify releases; they are not a contract that application code will keep working across upgrades.

Docs describe current behavior for orientation. They are not a support or “stable API” list. See [`UPGRADE.md`](UPGRADE.md).

Typical starting points today (convenience only, not a supported surface): `SqlRuntimeFactory` / `DataRuntime`, `SelectQuery`, `Session`.

See [`CHANGELOG.md`](CHANGELOG.md) for release history and [`docs/quickstart.md`](docs/quickstart.md) for a first end-to-end walkthrough.

## Current Scope
- Definitions: mutable `Definitions` authoring built into sealed `Registry` snapshots, object-owned plain-data storage, read-only runtime contracts, shared metadata, and class-based extension points.
- Field metadata and conversion: field types, representations, codecs, and the `ConversionGateway` used to convert values through canonical PHP representations.
- Mapper runtime: recursive mapping across arrays, `stdClass`, and public-property DTOs, with definition-aware resolution, `FieldMap` support, delayed object creation for constructor and readonly targets, and reusable mapper/writer/resolver registration through `MapperManager`.
- Query model: database-independent `SelectQuery`, field and relation refs, selections, aliases, semantic value operations, aggregates, subqueries, joins, conditions, grouping, ordering, and pagination.
- Bound execution: optional execution binding through `ON\Data\Database\QueryExecutorInterface`, plus `DataRuntime` / `SqlRuntimeFactory` and `ON\Database\ConnectionConfig`.
- Relation loading: structured relation selection for nested results, loader-owned join or separate-query execution, and parser-backed result assembly for built-in `BelongsTo`, `HasOne`, `HasMany`, `FirstOfMany`, and `M2M` relations.
- ORM persistence through a record store, writable projections, explicit writes and transactional execution using ON\Database.
- Query result export: array results by default, read-only `stdClass` and public-property class export, and writable `stdClass` or mutable public-property DTO query export with flat projection provenance.
- `DataRuntime::session()` opens an `ORM\Persistence\Session`. Use `create()`, `update()` and `flush()` for explicit writes. A writable query tracks changes to the loaded DTO automatically.
- Request policies apply through `forUser($actor)` or `forUser(null)`. The [built-in behaviors](docs/behaviors.md) use V2 session hooks. [Port custom write handlers](docs/orm/v2.md#public-runtime) through `ON\Data\Behavior\WriteBehavior`.

## Query shape and persistence source are independent

The result object is flat, but writable query export remembers where each property came from. A property aliased from a related field still updates the underlying table column when you call `flush()`. This works through writable query provenance and flat projection adoption.

Using a database and the registry that defines `$users`,

```php
$runtime = ON\Data\DataRuntime::fromDatabase($database);
$session = $runtime->session($registry);
$q = $session->query($users);
$user = $q
    ->select(
        $q->id,
        $q->company->name->as('name'),
    )
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$user->name = 'Dell';

$session->flush();

// Updates companies.name.
```

For inbound DTOs, pass the collection or a compatible `SelectQuery::projection()` to `create()` or `update()`. The [V2 guide](docs/orm/v2.md) covers authorization, ordering and the result of a flush.

## Query result modes

Bound queries return arrays by default. Object export is opt-in through `to(...)`.

```php
$query->fetchAll()
    // list<array<string, mixed>>

$query->fetchOne()
    // array<string, mixed>|null

$query->iterate()
    // iterable<array<string, mixed>>

$query->to(stdClass::class)->fetchAll()
    // list<stdClass>

$query->to(UserRow::class)->fetchAll()
    // list<UserRow>
    // UserRow is a public-property (or constructor-promoted) class

$query->to(stdClass::class)->writable($session)->fetchAll()
    // tracked writable stdClass objects

$query->to(UserRow::class)->writable($session)->fetchAll()
    // tracked writable mutable public-property DTOs (concrete, non-readonly)
```

Read-only object export also supports lazy iteration: `to(...)->iterate()` yields objects one row at a time. `writable(...)->iterate()` is intentionally unsupported; use `fetchAll()` or `fetchOne()`.

Writable flat projections keep source identities in a separate overlay for session tracking. Public array and object results contain the selected fields.

See [`docs/query/bound-execution.md`](docs/query/bound-execution.md) and [`docs/query/query-model.md`](docs/query/query-model.md) for execution and export details.

## Read-only DTO export

```php
final class UserRow
{
    public int $id;
    public string $name;
}

$q = $runtime->query($users);

$rows = $q
    ->select($q->id, $q->name)
    ->to(UserRow::class)
    ->fetchAll();
```

Public-property class export requirements:

- `stdClass` is supported.
- User-defined public-property classes are supported for read-only export.
- Public result keys must match public properties (or constructor/promoted parameters via the mapper).
- Nested typed object properties may be materialized into their declared classes when supported.
- Array relation/list properties annotated as `@var list<stdClass>` (or another item class) receive arrays of those items; bare `array` properties keep nested arrays.
- Writable export supports `stdClass` and concrete, non-readonly DTOs with mutable public properties.

## Writable export requirements

- Writable export requires `to(stdClass::class)` or `to(MutableDto::class)` (concrete, non-readonly, mutable public properties).
- Writable export requires an explicit `Session`.
- Binding and provenance are compiled only for writable export, not for normal fast array queries or read-only object export.
- One binding is compiled per fetch operation and reused across rows.
- Each tracked object has its own baseline.

## Current Limitations

- Structured relation loading supports the built-in `BelongsTo`, `HasOne`, `HasMany`, `FirstOfMany`, and `M2M` relation types.
- Built-in `FirstOfMany` loading is separate-query-only, uses windowed ranking on supported SQL backends, and requires deterministic relation-level `orderBy` metadata; JOIN loading is intentionally unsupported.
- No automatic relation cascade writes or broad orphan-removal policy unless explicitly implemented by a relation planner. Relation definition `cascade()` / `load()` metadata is stored for interoperability with external Cycle ORM schema tools; `ON\Data` Session persistence does not interpret those flags. Use `exclusive()` for owned-child unlink deletion.
- A non-empty `flush()` requires a top-level transaction on an idle connection.
- No optimistic locking or stale-row revision conflict handling beyond representation sync baseline checks.
- No lazy loading.
- No `EntityManager`, `UnitOfWork`, global event bus, proxies, or generated model layer.
- A `ReportHook::BeforeCommit` handler can veto a write. Use session hooks in place of the removed `WriteValidatorInterface`.
- No `Session::refresh()` of an existing row. Insert and update recover omitted insert columns and `DatabaseGenerator` update columns through `RETURNING` or a follow-up select when the adapter can.
- Writable iteration is not supported yet.
- Flat projection provenance is available for writable `stdClass` and mutable public-property DTO query export.

## Namespace

Production code autoloads from the `ON\Data\` namespace.

## Installation

Use PHP 8.3 or newer. In a checkout of this branch, run `composer install`. See [application setup for V2](docs/orm/v2.md#installation) before integrating ON\Database.

## Quality Commands

```bash
composer install
composer validate --strict
composer dump-autoload
composer test
composer analyse
composer check-style
composer check
```

GitHub Actions runs `composer validate --strict` and `composer check` on PHP 8.3 and 8.4 (see [`.github/workflows/ci.yml`](.github/workflows/ci.yml)). PHPStan remains at level 1 for now.
## Documentation

- [`docs/quickstart.md`](docs/quickstart.md) is the recommended first walkthrough.
- [`CHANGELOG.md`](CHANGELOG.md) lists release history.
- [`UPGRADE.md`](UPGRADE.md) — what docs mean, and that there is no compatibility promise.
- `docs/README.md` is the full documentation index.
- [`docs/read-write.md`](docs/read-write.md) is the birds-eye read/write pipeline (necessary steps, then current class pointers).
- `docs/definition-api.md` documents the canonical registry and definition API.
- `docs/definition-extension-guide.md` documents supported definition extension points and storage rules.
- `docs/mapper-runtime-guide.md` documents the mapper runtime, conversion system, and runtime registration surface.
- `docs/recursive-mapping-behavior.md` documents recursive mapping behavior and runtime traversal rules.
- `docs/query/query-model.md` documents the current query model, result export, and reference types.
- `docs/query/expressions-and-conditions.md` documents query expressions, aliases, and condition building.
- `docs/query/grouping-ordering-pagination.md` documents grouping, ordering, and pagination.
- `docs/query/bound-execution.md` documents bound execution, result modes, and the data runtime.
- `docs/query/relation-loading.md` documents relation selection, nested loading, and loader ownership boundaries.
- `docs/orm/foundation.md` documents ORM foundation concepts, state primitives, representation lineage, sync conflicts, and relation guardrails.
- `docs/orm/persistence.md` documents the ORM persistence pipeline, affected-row validation, SQL command executor boundary, generated-key support, relation persistence planning boundary, and write-side limitations.
- `docs/orm/representation-schema.md` documents representation schema, flat projection adoption, mapper/query/tracking boundaries, and scalar sync guardrails.
- `docs/orm/writable-select-query-projections.md` documents writable `SelectQuery` projection provenance, flattened related-field updates, relation intent from queried objects, and current projection boundaries.
- `docs/orm/session-save-api.md` documents `update` / `create` / `detach` / `sync` / `flush`, `SelectQuery::projection()`, and `RepresentationIntentStore`.
- [`docs/runtime.md`](docs/runtime.md) covers request policies, behavior hooks, validation, array inputs, and explicit relationship replacement.
- [`docs/behaviors.md`](docs/behaviors.md) documents the built-in behaviors (`Timestamps`, `Blameable`, `SoftDeletes`, `TenantScoped`, `Slug`, `Auditable`), `BuiltinBehaviors` standalone service wiring, and optional `Slug` capabilities.
