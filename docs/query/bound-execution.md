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

## Dotted aliases

Selecting `$posts->author->name` or `'author.name'` loads the author's name at `$row['author']['name']` or `$dto->author->name`. Fields selected through `$posts->author->select(...)` share the same object. An absent author gives `null`, while an author with a null name gives `['name' => null]`. Writable results and reopened schemas follow the same rules.

| Selection | Result for an author named Ada |
|---|---|
| `$posts->author->name` | `['author' => ['name' => 'Ada']]` |
| `$posts->author->name->as('authorName')` | `['authorName' => 'Ada']` |
| `$posts->author->name->as('details.writer')` | `['details' => ['writer' => 'Ada']]` |

An unaliased field on a to-many relation loads a list under the relation name. Use an explicit scalar alias such as `$users->posts->title->as('postTitle')` for a SQL join with one row per match or for streaming with `iterate()`.

Dotted column names in derived tables remain single SQL identifiers. For example, `$wrapped->field('details.code')` selects one column and exposes its value at `$row['details']['code']`. Dots inside JSON values stay literal.

Fields from manual joins are read-only. Reuse the original query for those fields because a projection alone cannot recreate the join conditions.

A scalar and a group cannot share a name, and a top-level presentation group cannot use the name of a declared relation or registered relation alias. Explicit `ObjectSelection` groups and dotted presentation aliases compile to the same schema structure. The query rejects conflicting selections even when no rows match.

When the first segment names a relation, the query loads that relation. For a post whose `authorId` references `authors.id`, these selections produce an author with `code` and `name` in either call order.

```php
$posts->select($posts->id, $posts->authorId->as('author.code'));
$posts->author->select('name');
```

This selects the same fields as `$posts->author->select($posts->author->id->as('code'), 'name')`. The author's access rules apply. An absent or filtered author gives `null`. Use `fetchOne()` or `fetchAll()` for relation loads. Detached queries stream presentation groups, empty objects and PHP computations with `iterate()`. Private inputs can include fields from flat to-one joins. Each consumed row evaluates its own computations. Breaking the loop after the first result leaves the other rows unevaluated. Writable queries and selected relation graphs still require `fetchOne()` or `fetchAll()`. A keyless collection supports detached iteration, while `count()` requires root identity.

A field under a relation must come from that relation or be a local foreign key paired with its target on a direct, fixed, to-one link. An unrelated field such as `$posts->title->as('author.description')` raises an exception. Use a separate group such as `details.description` for post fields.

On writable objects, `$post->author->code` belongs to the author. Primary keys cannot be edited. If the reference targets a writable business key, editing it changes that field on the author. Select and edit `$post->authorId` directly to change which author the post references.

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

Writable queries fetch omitted primary keys privately. An explicitly selected path such as `$users->company->id` is visible at `$user->company->id`. Tracking requires a complete fetched root identity.

For structured DTO collections, the loader assembles and maps one public root at a time after loading the related records. Each mapper receives the usual row array. A custom mapper inspecting the parent collection should treat it as a single-pass iterable. The session publishes the batch only after every root has mapped successfully.

### Writable export

- Call `to(...)->writable($session)` to track the exact objects returned by `fetchOne()` or `fetchAll()`. The default writer requires a mutable target.
- Before executing SQL, the query checks the compiled schema and calls `WritableQuerySessionInterface::assertWritable($schema)`. This lets the session reject a locked store or foreign registry even for an empty result.
- Query projects each row into the PHP array used by Mapper. Read-only queries project directly to arrays without creating `RecordRepresentation`s or edit baselines. For writable queries, `RepresentationBuilder` builds a `RecordRepresentation` tree alongside the public arrays and binds each DTO to its occurrence before a parent constructor can reorder the children. Hidden keys stay outside the DTO.
- After mapping succeeds, `WritableQuerySessionInterface::track(WeakMap $bindings)` receives the mapped objects paired with their query `RecordRepresentation`s. The session extracts confirmed records and key slices from those representations, validates the finished objects, settles edit baselines, and publishes the records, relation membership, and attachments together.
- The loader's knowledge of membership is separate from the DTO property. `Session` translates `RecordRepresentation` coverage into `RecordStore` key slices only for navigable key-matching steps, so loading `latestImage` can report `Full` on the property while leaving the broader `images` slice unknown. An explicitly selected relation still contributes its rows when the DTO has no corresponding property. Only mapped objects receive edit baselines.
- The session reads mapped properties through the same Mapper gateway used for sync. Use `MapFrom` for export and `MapTo` or a custom mapper for reads. Writable properties must preserve the PHP values used as [selection baselines](../orm/session.md#selection-baselines).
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

Plain root reads without those features still pass the original query instance to the executor. Custom executors should inspect the query they receive: a prepared fetch receives its execution copy.

`getFetchSchema()` remains available on the reusable query. It exposes the schema from the last successfully prepared `fetchAll()` or `fetchOne()`, even when execution returns no rows or fails. Plain reads that skip schema compilation leave it null. It is diagnostic metadata, not a retained load runtime. Iteration keeps the existing raw-row semantics and does not compile a fetch schema.

`count()` keeps caller-authored joins and filters while ignoring relation load selections. An inner joined load can therefore return fewer roots than `count()`; express required relation membership with a filter or explicit join when the count should include that restriction.

`count()` copies and reshapes the live query, then runs ordinary `fetchOne()` on an aggregate select. Bound executors must translate ordinary aggregate expressions. Grouped and composite-key counts also emit a derived `FROM` (`SelectQuery::as(...)`) that the executor must support. There is no executor-specific count API.

Built-in relation loaders keep ownership of join versus separate-query execution decisions.

## Detaching

`detach()` removes the executor binding in place and returns the same query object.

Selections, conditions, grouping, ordering, pagination, and cached references are preserved.
