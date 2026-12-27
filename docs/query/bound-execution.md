# Bound Execution

`SelectQuery` can be either unbound or bound to a neutral query executor.

## Unbound queries

The `query()` helper creates an unbound query:

```php
$u = query($users);

$u->isExecutable(); // false
```

Calling `fetchAll()`, `fetchOne()`, `iterate()`, or `count()` on an unbound query throws `QueryNotExecutableException`.

## Bound queries

You can bind an executor directly:

```php
use ON\Data\Query\SelectQuery;

$u = new SelectQuery($users, $executor);
```

Use the built-in SQL runtime to open a PDO connection from a DSN.

```php
use ON\Database\ConnectionConfig;
use ON\Data\Database\SqlRuntimeFactory;

$runtime = (new SqlRuntimeFactory())->connect(new ConnectionConfig('sqlite:/path/to/app.sqlite'));
$u = $runtime->query($users);
```

`SqlRuntimeFactory::connect()` opens an ON\Database connection shared by queries and sessions.

Pass an existing PDO handle to reuse its connection settings or in-memory SQLite database. End any external transaction before flushing a session.

```php
use ON\Data\Database\SqlRuntimeFactory;

$runtime = (new SqlRuntimeFactory())->create($pdo);
```

The PDO wrapper enables exception mode, preserves SQL result labels with `PDO::CASE_NATURAL`, and uses native prepares where supported.

When the application already owns an `ON\Database\Database`, use `DataRuntime::fromDatabase($database)` to share the same connection, prefix and dialect settings. Custom database adapters belong in ON\Database.

Use `new SqlRuntimeFactory(insertReturning: false)` if a custom SQLite, MariaDB, or SQL Server connection needs insert readback by key. A MariaDB adapter can opt in with `insertReturning: true` when its server supports `INSERT ... RETURNING`.

The compiler supplies dialects for SQLite, PostgreSQL, MySQL, MariaDB, and SQL Server. PDO execution requires the corresponding PHP extension (`pdo_sqlite`, `pdo_pgsql`, `pdo_mysql`, or `pdo_sqlsrv`). PDO yields rows lazily to ON\Data, and the driver may buffer its result set.

## Result modes

Bound queries return arrays by default. Object export is opt-in through `to(...)`.

Queries created by `DataRuntime::query()` use the runtime's `ConversionGateway` for object export, including when reopened from a `RepresentationSchema`. Standalone `SelectQuery` instances accept an optional `gateway:` argument and use `Mapping::getDefaultGateway()` when it is omitted.

`to($class)` accepts targets supported by a writer on that gateway, including interfaces and abstract classes handled by custom writers. Prepend a custom writer if it should take priority over a built-in writer that also accepts the target.

`SelectQuery::count()` always executes as a scalar aggregate path: it does not apply `to(...)`, `writable(...)`, or relation loading on the count copy. See [`query-model.md`](./query-model.md#counting-matching-rows).

| Call | Result |
| --- | --- |
| `$query->fetchAll()` | `list<array<string, mixed>>` |
| `$query->fetchOne()` | `array<string, mixed>\|null` |
| `$query->fetchOne($identity)` | same, with a temporary primary-key constraint (see below) |
| `$query->iterate()` | `iterable<array<string, mixed>>` |
| `$query->to(stdClass::class)->fetchAll()` | `list<stdClass>` |
| `$query->to(UserRow::class)->fetchAll()` | `list<UserRow>` with DTO-derived projection when no explicit `select()` / relation selection was configured |
| `$query->to(stdClass::class)->writable($session)->fetchAll()` | tracked writable `stdClass` objects |
| `$query->to(UserRow::class)->writable($session)->fetchAll()` | tracked writable mutable public-property DTOs (including DTO-derived flat fields and nested relations) |

On a collection-root query with its default root selection, `to(Dto::class)` derives the projection from the DTO's visible public properties. Use `#[MapFrom('company.name')]` for aliases and flat related fields, a nested DTO type for a to-one relation, and `#[MapCollection(ChildDto::class)]` for a to-many relation. The collection attribute also works on readonly promoted properties; `@var list<ChildDto>` and `@param list<ChildDto>` list types require opting into `PhpDocListItemTypeExtractor` on `ConversionGateway` (where `#[MapCollection]` still takes precedence). The compiler skips `#[Hidden]` and unmapped defaulted properties.

`stdClass`, interfaces, abstract classes, and classes with no declared visible public properties keep the default root scalar selection. Explicit `select()` or relation selections before `to(...)` take precedence.

Read-only object export also supports lazy iteration: `to(...)->iterate()` yields objects one row at a time. `writable(...)->iterate()` is intentionally unsupported; use `fetchAll()` or `fetchOne()`.

### Identity fetch

`fetchOne($identity)` is sugar for constraining the root collection primary key for that execution only. `$identity` may be a scalar (single-column PK), an associative or positional composite array, or a `Key`. The constraint is tagged `ConditionTag::IDENTITY` and AND-combined with existing user `where()` clauses on an execution copy. It never changes the reusable query's conditions, including when an executor makes a nested identity fetch or throws.

Identity fetch requires a collection-root query (`FROM` is a collection, not a derived/`as()` query source). Nested or aliased query sources raise `InvalidArgumentException`. Wrong arity or a `Key` for another collection raises the usual primary-key exceptions from `Collection::getKey()`.

```php
$row = $runtime->query($users)->fetchOne(2);
$row = $runtime->query($users)->where(x()->eq($users->active, true))->fetchOne(2);
$row = $runtime->query($postUser)->fetchOne(['post_id' => 1, 'user_id' => 2]);
$row = $runtime->query($users)->fetchOne($users->getKey(2));
```

Writable queries fetch omitted primary keys privately. An explicitly selected path such as `$users->company->id` remains public as `company.id`. Tracking requires a complete fetched root identity.

For structured DTO collections, the loader assembles and maps one public root at a time after loading the related records. Each mapper receives the usual row array. A custom mapper inspecting the parent collection should treat it as a single-pass iterable. The session publishes the batch only after every root has mapped successfully.

### Writable export

- Call `to(...)->writable($session)` to track the exact objects returned by `fetchOne()` or `fetchAll()`. The default writer requires a mutable target.
- The execution prepares one schema per fetch. Custom `WritableResultHandler` implementations choose between two binding modes via `WritableResultHandler::records()`:
  - **Store-backed mode (`records()` returns a `RecordStore`):** The fetch runs inside a `RecordStore::atomic()` transaction, loads directly into that store (including slice coverage), binds temporary contextual selections onto canonical records, captures each mapped object's `(Record, context)` binding in a `WeakMap` before its parent constructor runs, and calls `WritableResultHandler::attach($schema, $objects, $bindings)` without allocating `FetchedRow` trees or calling `track()`. Temporary execution contexts are released after `attach()` completes or fails.
  - **External logical export mode (`records()` returns `null`):** `WritableResultHandler::track($query, $schema, $rows, $observations)` receives a list of `ON\Data\Query\Result\FetchedRow` trees derived from the bound selections. Access `$row->sources[$source->getPathKey()]` for logical fields, including hidden identities. Use `$row->relations[$path]` for the corresponding child row, null or ordered list of rows. The rows follow fetch order. Direct `FetchedRow` construction requires a `RelationLoadKnowledge` entry in `coverage` for each relation, even when the result is empty or null. Use `$row->childrenFor($path, $items)` to match a collection in DTO order, and `$row->coverage[$path]` to distinguish a complete empty collection from a filtered or paged one. Each mapped row carries its exact object in `$row->object`, even when a parent constructor sorts its children. The fourth argument, `$observations`, contains logical rows and coverage slices grouped by branch and collection. It can include private correlation keys. Keep those keys out of the public result.
- The session reads the mapped properties through the same Mapper gateway used for sync. DTOs can use `MapFrom` for export and `MapTo` or a custom mapper for reads. The mapped values become [selection baselines](../orm/v2.md#selection-baselines).
- A custom mapper that reuses a tracked instance for a different fetched source causes tracking to fail. If mapping or tracking fails, the session keeps its earlier records and attachments.

## Execution methods

Bound queries expose:

- `fetchAll()`
- `fetchOne(?$identity = null)`
- `iterate()`
- `count()`

`fetchAll()`, `fetchOne()`, and `iterate()` each create a local `LoadRuntime` after resolving the query's executor. The query does not cache the runtime, parser results, or identity rows. `LoadRuntime` uses a fast path when no row assembly is needed; `iterate()` still rejects relation selections because structured loading may need the full parent batch.

### Reusing a query

Fetch preparation uses the existing `SelectQuery::copy()` for writable queries, relation references, joins, and identity fetches. Loader-generated joins and selections belong to that execution copy. Changing a relation from `join()` to `separate()` after a fetch therefore starts from the authored query rather than a previously prepared SQL shape. Failed preparation or execution also leaves the authored shape intact.

Plain root reads without those features still pass the original query instance to the executor. Custom executors should inspect the query they receive: a prepared fetch receives its execution copy. Writable handlers receive that same per-fetch query in `prepare()` (and in `track()` for external logical-row handlers), along with the prepared `RepresentationSchema` (also passed to `attach()` for store-backed handlers). They still track the exact object instances returned to the caller.

`getFetchSchema()` remains available on the reusable query. It exposes the schema from the last successfully prepared `fetchAll()` or `fetchOne()`, even when execution returns no rows or fails. Plain reads that skip schema compilation leave it null. It is diagnostic metadata, not a retained load runtime. Iteration keeps the existing raw-row semantics and does not compile a fetch schema.

`count()` keeps caller-authored joins and filters while ignoring relation load selections. A prior fetch no longer changes the count by leaving loader-generated joins on the reusable query. An inner joined load can therefore return fewer roots than `count()`; express required relation membership with a filter or explicit join when the count should include that restriction.

`count()` copies and reshapes the live query, then runs ordinary `fetchOne()` on an aggregate select. Bound executors must translate ordinary aggregate expressions. Grouped and composite-key counts also emit a derived `FROM` (`SelectQuery::as(...)`) that the executor must support. There is no executor-specific count API.

Built-in relation loaders keep ownership of join versus separate-query execution decisions.

## Detaching

`detach()` removes the executor binding in place and returns the same query object.

Selections, conditions, grouping, ordering, pagination, and cached references are preserved.

## Architecture boundary

- `SelectQuery` depends only on `QueryExecutorInterface`.
- Backend translation, semantic checks, SQL generation, and result fetching stay backend-owned.
- The data layer should remain useful even when an optional ORM is absent.

The necessary read steps (declare, path vs fetch, convert, assemble, materialize, optional tracking) are in [`../read-write.md`](../read-write.md).
