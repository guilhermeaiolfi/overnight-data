# Overnight Data

`ON\Data` is a standalone PHP data-layer library focused on metadata definitions, value conversion, mapping, database-independent read-query modeling, relation loading, and ORM persistence.

ON\Data runs independently of the Overnight framework. Install PHP 8.3+, PDO with the driver for your database, and [ON\Database](https://github.com/guilhermeaiolfi/overnight-database). See [Composer setup](docs/orm/session.md#installation).

## Stability

This package does **not** offer a SemVer compatibility promise. Version tags identify releases; they are not a contract that application code will keep working across upgrades.

Start with the [quickstart](docs/quickstart.md) or browse the [developer guides](docs/README.md).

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
- Request policies apply through `forUser($actor)` or `forUser(null)`. The [built-in behaviors](docs/behaviors.md) use session hooks.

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

For inbound DTOs, pass the collection or a compatible `SelectQuery::projection()` to `create()` or `update()`. The [session guide](docs/orm/session.md) covers authorization, ordering and the result of a flush.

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

The session tracks source identities privately. Public array and object results contain the selected fields.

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
- A `ReportHook::BeforeCommit` handler can veto a write.
- No `Session::refresh()` of an existing row. Insert and update recover omitted insert columns and `DatabaseGenerator` update columns through `RETURNING` or a follow-up select when the adapter can.
- Writable iteration is not supported yet.
- Flat projection provenance is available for writable `stdClass` and mutable public-property DTO query export.

## Namespace

Production code autoloads from the `ON\Data\` namespace.

## Documentation

See the [developer guides](docs/README.md) for examples and API details.
