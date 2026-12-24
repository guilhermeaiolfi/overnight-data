# ORM Foundation

> **Legacy reference.** This page describes the original session and its extensions. For the default session on this branch, see the [V2 runtime](v2.md#public-runtime).

This guide describes the current ORM model and component responsibilities. See [`persistence.md`](./persistence.md) for command execution, [`session-save-api.md`](./session-save-api.md) for write examples, and [`representation-schema.md`](./representation-schema.md) for the schema model.

The current implementation includes production record state, representation tracking, scalar sync, explicit relation editing (`RelationEditor`), relation persistence planning, scalar command planning, flush orchestration, session orchestration, and parameterized SQL command execution. It still does not include lazy loading, generated repositories, service containers, events, proxy objects, `EntityManager`, or `UnitOfWork`.

The library remains standalone `ON\Data`. The Registry remains the owner of one plain-array definition tree, and definition objects remain wrappers over that array. ORM state, unit-of-work behavior, identity maps, lazy loading, relation write planning, and representation synchronization rules belong outside the Registry.

## Persistence Model

The ORM foundation is not the classic "entity object = row" model. The flow is:

```text
database/query -> RecordState -> Representation
Representation -> sync() -> RecordState -> flush() -> database
```

`Session::flush()` applies staged write intents, synchronizes tracked objects, plans relation changes, and executes commands transactionally. `sync()` provides early synchronization and validation without database writes. The ORM persists synchronized record state. The necessary read and write steps, and where they currently live, are in [`../read-write.md`](../read-write.md).

`FieldType` implementations and representations remain the conversion authority. SQL dialects are implemented at the SQL compiler boundary.

Mapping uses `map($source)->to(...)`; query object targets use the same direction.

## RecordState

A `RecordState` is the canonical in-memory state for one persistent record identity. It owns the current and original field values that the flush pipeline uses to plan writes.

It stores:

- collection name;
- complete or known field values in canonical PHP representation;
- original clean snapshot;
- current synchronized values;
- dirty fields;
- lifecycle state;
- identity values through `ON\Data\Key`, including composite keys.

Identity is first-class through the existing `ON\Data\Key` type. It includes the collection name, primary-key values in definition key order, composite-key support, and canonical PHP values.

Each `RecordState` also has a stable ORM record target hash via `getStateHash()`. For clean persisted records this can be the `Key` hash. For new unsaved records it is a local in-memory tracking hash that stays stable if the record later receives a database key through `markClean($key)`. This hash is not database identity, persistence state, or optimistic locking; it lets the session distinguish multiple unsaved records in the same PHP process/session.

## Representation

A representation is a PHP value that exposes data to the user. It may be a class object, `stdClass`, array projection, DTO, or a future dynamic model.

Representations are not automatically the source of truth. They can drift from the record state until explicitly synchronized.

## RepresentationState

A `RepresentationState` binds an applied `RepresentationSchema` to one tracked object. `RepresentationStateStore` holds that association in a `WeakMap`.

The state maps each source path to its `RecordState` and stores baseline values by field path. The empty source path binds the root record, including for relation-only representations. The schema supplies field writability and relation definitions. `RelationStateStore` holds relation membership and completeness.

A present `null` baseline means the field was observed with a null value. An absent baseline means there is no previously observed value to compare against. Writable query hydration records what the object loaded, even when another representation has pending edits on the same record.

A single representation may map to multiple records and collections:

```php
$row = $query
    ->select(
        $u->id,
        $u->name->as('userName'),
        $u->posts->id->as('postId'),
        $u->posts->title->as('postTitle'),
        $u->posts->author->id->as('authorId'),
        $u->posts->author->name->as('authorName'),
    )
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$row->userName = 'New user';
$row->postTitle = 'New post';
$row->authorName = 'New author';

$session->sync($row);
$session->flush();
```

This is valid only when the ORM knows lineage:

```text
userName   -> users[id].name
postTitle  -> posts[id].title
authorName -> authors[id].name
```

`sync($row)` updates three `RecordState` instances. `flush()` writes the dirty record states.

## Sync

Use `create()` for a new row and `update()` for an existing row. Both stage intent; a root needs a supplied or tracked schema, while a nested object can inherit its owning relation's schema. Primary-key presence does not choose create versus update.

```php
$session->update($dto, $schema);
$session->flush(); // admit the staged graph, synchronize, then write
```

`sync($object)` on an untracked root adopts its schema graph: `create()` links adopted nested children (new or existing), while `update()` adopts nested children and links **newly created** children only without altering existing relation membership. On an already-tracked object without a pending intent/schema, `sync($object)` synchronizes scalar fields only and never walks or mutates relation membership from DTO properties. An untracked object without explicit update intent defaults to a new record. `sync($object, $schema)` can admit a new entity-shaped root; mixed projections need existing concrete bindings or the staged write API. See [`session-save-api.md`](./session-save-api.md) for lifecycle, explicit relation editing, and flat-source operations.

`sync()` without an argument applies pending intents and synchronizes tracked scalar fields (collecting existing relation changes from `RelationStateStore` without reading DTO relation properties). Pre-flush synchronization uses the same scalar-only path for already-tracked objects. Unresolved staged intents fail before database writes.

Deletion and relation unlinking remain explicit:

```php
$session->relation($owner, 'posts')->detach($child); // unlink only (keeps post row on nullable relations)
$session->remove($user); // requires an already-tracked object representing one root record (DELETE row)
$session->flush();
```

`identify($collection, $key)` attaches a key-only existing reference (accepting `Key`, key array, or scalar single-field PK) without querying or writing its fields. `relation($owner, $relation)` returns a fluent [`RelationEditor`](../../src/ORM/Relation/RelationEditor.php) for explicit attach/detach/replace/set/clear/diff operations.

Write admission happens before the flush transaction. When persistence fails, the flush executor restores record values, identity, lifecycle, and tracked field baselines together. Admitted writes stay tracked for retry.

## Conflict Detection

Synchronization is conflict-aware, whether requested explicitly or performed during flush.

Field-level conflict rule:

```text
If a baseline exists for field X,
and both the representation and record have values that differ from that baseline,
and their current values differ from each other,
then sync rejects with a representation conflict.
```

Example:

```text
RecordState value = A1

Representation 1 baseline = A1
Representation 2 baseline = A1

Representation 2 changes A1 -> A2
$session->sync($representation2)

RecordState value = A2

Representation 1 changes A1 -> A3
$session->sync($representation1)
```

The default result is conflict. The ORM must not silently overwrite `A2` with `A3` because representation 1 was based on stale data.

Scalar synchronization validates all plans as one batch: differing proposed values for the same concrete record field are rejected before any plan is applied. Missing properties are skipped; a present `null` is a value. Read-only fields are not written.

Explicit staged `update()` calls have ordered PATCH semantics: later patches to the same field win, as with successive explicit synchronization of those patches. This differs from conflicting edits to independently loaded writable objects. There is no public overwrite conflict policy or `Session::refresh()`.

## Runtime Stores

`SessionContext`, owned by `Session`, holds four runtime stores:

```text
ON\Data\Key / RecordState state hash -> RecordState
weak representation object -> RepresentationState
owner record + relation name -> to-many / to-one relation state
weak representation object -> staged RepresentationIntent
```

Classic ORMs usually map identity to entity object. This ORM maps identity to record state, then allows many representations over that state.

`RecordStateStore` is the record-state registry. It indexes each known state by its stable local state hash and, when available, by its database `ON\Data\Key` hash. A new record keeps its local state hash after it receives a generated database key through `RecordState::markClean($key)`; the state hash must not be rewritten to the key hash, because existing bindings use that stable local handle.

The store is responsible for aliasing both handles to the same `RecordState`. Scalar insert/flush logic calls `RecordStateStore::indexKey($state)` after assigning a generated key so keyed references can resolve the same state that was previously known only by local state hash.

`RepresentationSourceReader` reads primary keys from the assembled identity overlay at the paths bound by each schema source. Source paths distinguish different occurrences of the same collection. Attachment resolves concrete records from structural schemas.

`RecordStateStore` is not an object identity store. It strongly owns record state for the current session/unit of work. `RelationStateStore` also strongly owns to-many and to-one relation runtime state for the session. `RepresentationIntentStore` uses weak object keys for staged create/update intent and source operations.

`RepresentationStateStore` remains separate and tracks PHP representation object identity with weak keys. It does not keep representation objects alive in long-lived workers. When a representation object becomes otherwise unreachable, its store entry can disappear after garbage collection.

Use one `Session` per request/job in long-lived workers. If a session is intentionally reused, call `Session::clear()` to clear record, representation, relation, and intent stores between jobs.

## SelectQuery Integration

`SelectQuery` is the read-query API.

Result targets keep the existing mapping direction:

```php
$query->to(User::class);
$query->to(UserSummary::class);
$query->to(stdClass::class);
// Omit to() for array results.
```

A `SelectQuery` with a target representation and no explicit `select()` or relation selection uses:

- the root collection's default scalar field selection for `stdClass`, array results, or classes with no declared visible public properties (such as private-property classes using a custom mapper);
- a DTO-derived projection for concrete public-property DTO classes (selecting only the DTO's fields, `#[MapFrom('relation.field')]` flat paths, and typed nested relations, while skipping `#[Hidden]` and unmapped defaulted properties).

```php
$users = query($users)
    ->to(User::class)
    ->fetchAll();
```

Conceptually, that means:

```text
select the root collection's default scalar fields (or the DTO's declared shape)
map/hydrate each row to User
track one root RecordState per row when ORM tracking is active
```

Root default fields are all normal root scalar fields.

Default root selection is root-only unless the target DTO explicitly declares a relation property; otherwise pass a `RelationRef` to `select()` (or configure the ref before fetch) for nested loading:

```php
$u = query($users);

$users = $u
    ->select(
        $u->posts->select('id', 'title'),
    )
    ->to(User::class)
    ->fetchAll();
```

A bare `$u->posts` in `select()` loads all visible related fields. Relation-only `select()` keeps default root scalars.

`stdClass` and array targets use the same omitted-selection rule:

```php
$rows = query($users)
    ->to(stdClass::class)
    ->fetchAll();

$rows = query($users)->fetchAll(); // arrays
```

Both produce root field representations. When ORM tracking is active, each `stdClass` object can be tracked as a root record representation.

An explicit scalar selection replaces the default root scalar selection:

```php
$rows = query($users)
    ->select($u->id, $u->name)
    ->to(UserSummary::class)
    ->fetchAll();
```

That uses the explicit selection. Existing implicit selections can provide hidden identity fields required by the query shape. `writable()` does not add primary-key columns; missing fetched identity raises an error rather than adopting a fetched object as new.

Writable results require lineage. A selected direct field can be writable if identity data is available:

```php
$u->name->as('userName');
```

An expression is read-only by default:

```php
$u->name->upper()->as('title');
```

Expressions cannot safely reverse back into `users.name` without explicit support.

`writable($session)` requires a supported mutable object target: `stdClass` or a mutable DTO. Arrays are query projections, not tracked root objects. Partial object results can be writable when their selected fields have known lineage and identity. See [`writable-select-query-projections.md`](./writable-select-query-projections.md).

Hidden required fields must not appear in the final mapped representation unless explicitly selected or mapped.

Relation loading uses `RelationRef` branch configuration, including refs passed to `SelectQuery::select()`. There is no separate `with()` API.

Relations remain class-based and pluggable. Relation definitions remain the source of relation intent; ORM write behavior is implemented by relation persistence planners that interpret those definitions.

## Schema Metadata

Collection definitions own field types, relations, storage names, and primary keys. Representation schemas refer to that metadata rather than duplicating it in an entity metadata registry.

`RepresentationSchema` is the reusable mapping shape for roots and related items. `RepresentationState` binds it to concrete records.

The distinction is:

```text
RepresentationSchema
    reusable mapping shape

RepresentationState
    records by source path + baseline field values (object association lives in the store)
```

Concrete runtime attachment may need local record state that is more precise than collection + field + `sourcePath`. A structure-only schema is reusable, but it is ambiguous for multiple new child records:

```text
posts[no-key].title
posts[no-key].title
```

`RepresentationSchema` therefore remains structural only:

- field schemas store representation path, collection, field, writability, and `sourcePath`;
- relation schemas store representation path, owner collection, relation name, and the reusable related schema;
- concrete records are bound by source path in `RepresentationState`.

Source bindings point to concrete in-memory `RecordState` objects, including new unsaved records before any database key exists. Their stable local handle is `RecordState::getStateHash()`.

Sources of schema information:

1. Query selection lineage.
2. Collection/view definitions.
3. Mapper attributes such as `MapFrom` and `MapTo`.
4. Optional explicit schema for manually attached/new representations.

`MapFrom` and `MapTo` are naming hints. They are not enough for ORM persistence because the ORM also needs source collection, field lineage, identity, read/write status, and relation state.

## stdClass

`stdClass` is a first-class representation target.

A `stdClass` may be persistable if it has representation schema and lineage. A random `stdClass` without schema is only a projection unless explicitly attached with enough information.

## Partial Results

Partial arrays are query projections. Partial `stdClass` and mutable DTO objects can be writable for selected direct fields with known lineage and identity. Missing fields are not overwritten during sync; a present `null` is a write. Expressions are read-only by default.

## Relation loading

There is no lazy loading. Query-driven structured loads record membership completeness on `RepresentationRelationSchema` (`RelationLoadKnowledge`: Unknown / Partial / Full). Unqualified relation selections are Full; relation `where` / `limit` / `offset` are Partial. Only Full collections may remove absent members during reconciliation. An unloaded or partial relation must never be treated as the complete database membership.

## Cascades

`ON\Data` Session persistence does **not** interpret relation `cascade()` / `isCascade()` today. Built-in planners use `exclusive()` (and nullability) for unlink behavior instead.

Relation definitions still store `cascade` and `load` metadata because external tools (notably Overnight’s Cycle ORM schema generator) read those values when bridging definitions into Cycle schema options. Treat them as interoperability metadata for that path, not as ON\Data flush semantics.

ON\Data also does not implement lazy loading. Relation `load('lazy'|'eager')` is similarly stored for external schema consumers; query relation loading is always explicit through `RelationRef` configuration.

## Relation State

`ToManyRelationState` and `ToOneRelationState` own relation deltas and knowledge completeness for `RecordState` members. `RelationEditor` (`Session::relation($owner, $relation)`) is the explicit fluent editor and diff inspector (`RelationDiff`):

```text
unloaded
partial
full
```

Rules:

- adding (`attach`) or detaching (`detach`) a member works on unloaded, partial, and full collections (`detach` on a `full` collection rejects unknown targets);
- `replace()` requires a `full` collection (or a brand-new owner, which starts with an empty full baseline) and computes additions and removals;
- mutating plain arrays or object properties on a tracked DTO never implicitly adds, replaces, or clears relations during `sync()` or `flush()`.

Relation tracking state must be ORM-owned. A DTO may expose a plain array, but that array alone cannot distinguish:

```text
unloaded
partially loaded
fully loaded
loaded empty
full replacement
local projection change
```

For example, explicit relation editing via `Session::relation()`:

```php
$session->relation($user, 'posts')->attach($post)->detach($oldPost);
$session->relation($user, 'tags')->replace([1, 2]); // requires a fully loaded collection (or new owner)
$session->relation($user, 'profile')->set($profile); // HasOne requires known baseline on existing owners
$session->relation($post, 'author')->clear();      // BelongsTo allows clear() even when unloaded
$diff = $session->relation($user, 'posts')->diff();
```

Low-level runtime relation state operates directly on `RecordState` instances:

```php
$relationState->add($postRecord);
$relationState->remove($postRecord);
```

The default DTO array is not itself a change-notifying collection wrapper.

`ToManyRelationState` owns the owner record, relation name, load state, known `RecordState` items, pending additions/removals, and reusable child schema. Known items are the in-memory view, not necessarily the full database relation. `isEmptyKnown()` does not prove the database relation is empty.

Query hydration seeds baseline membership directly via `mergeBaseline()` with `RelationLoadKnowledge` (`Full`, `Partial`, `Unknown`). `ToOneRelationState` keeps baseline and current target `RecordState` identities (plus `baselineKnown`) so planners can distinguish unchanged, replaced, and cleared references.

Relation state records intent. `RelationEditor` applies each edit atomically and checks its target and baseline. During flush, after scalar synchronization, `ChangeSet::capture()` snapshots changed records and relation changes so stateless planners yield declarative `RowEffect` objects, and `FlushCompiler` binds targets, merges writes, validates conflicts/cycles, and orders writes into a `FlushPlan`. A backing collection adapter is not required, and a generic collection library does not own these ORM semantics.

## Synchronization responsibilities

`RepresentationReader` uses `map($object, gateway: $gateway)->shallow()->to([])` for scalar and relation paths in adoption, identification, query hydration, and sync. It maps the root and any object traversed by a dotted path once per read pass. Shallow mapping preserves arrays, iterables, and nested objects as written. To-one targets and to-many items therefore retain the original instances tracked by the session, even in cyclic graphs.

A literal dotted name on the mapped root takes precedence over traversal. Array paths accept numeric offsets. The reader distinguishes omitted mapped properties, invalid traversal, and present `null` values. Both scalar and relation paths use the names exposed by the mapper. The default object mapper omits properties marked `#[Hidden]`.

`RepresentationSyncer` reads current values, detects conflicts, and stages `StagedSync` / `SyncPlan` batches containing field updates after conflict validation. `StagedSync::apply()` writes planned values into records and acknowledges field baselines.

Several field updates can target one record. Persistence planning reads that record's aggregated dirty values and can emit one update command for all its changed fields. Sync plans do not assemble SQL commands.

## Where to make changes

| Change | Starting point |
| --- | --- |
| Public write operations and staged intent admission | `Session` |
| Admit inbound create and patch graphs | `RepresentationAdoptionEngine` |
| Prepare and track writable query results | `QueryResultHydrator` |
| Field conflicts, sync planning, and batch application | `RepresentationSyncer`, `StagedSync` |
| Edit relation membership explicitly and inspect diffs | `RelationEditor`, `RelationDiff`, `ToManyRelationState`, `ToOneRelationState` |
| Yield declarative relation row effects | `RelationPersistencePlanner` and each relation's `RelationPersistencePlannerInterface` planner |
| Transactional flush orchestration, compilation, and rollback | `ChangeSet`, `FlushCompiler`, `FlushPlan`, `FlushAttempt`, `FlushExecutor` |
| Convert command values or execute backend commands | `CommandExecutor` / `SqlCommandExecutor` |

`QueryResultHydrator` binds query results to sources and tracks loaded relations. `Session::identify()` attaches existing references by key. `Session::adopt()` registers an already-built state and its records.

Normal callers use `Session::flush()`. Low-level callers can compile `ChangeSet` instances with `FlushCompiler` or drive `FlushExecutor::flush()`, which opens and owns the root transaction. See [`persistence.md`](./persistence.md) for those boundaries.

## Current limits

The ORM does not provide lazy loading, generated repositories, proxy objects, a service container, an event system, an entity metadata registry, or separate `EntityManager` / `UnitOfWork` classes. There is no session transaction API, database optimistic locking, or `Session::refresh()`.

Write-path recovery of omitted insert columns and `DatabaseGenerator` update columns is implemented. It does not provide general refresh of an existing row.
