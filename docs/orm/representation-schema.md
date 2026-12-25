# ORM Representation Schema

Canonical spec for `RepresentationSchema`: durable **path + provenance** for a representation shape.

Related history (do not treat as competing specs):

- [`../architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md`](../architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md) — accepted: fetch (`LoadBranch`) vs schema paths
- [`../architecture/proposals/0001-representation-schema-as-reusable-model.md`](../architecture/proposals/0001-representation-schema-as-reusable-model.md) — reusable shape / `query($schema)` reopen (schema landed; reopen still open)
- [`../architecture/proposals/archive/0002-recursive-projection-levels.md`](../architecture/proposals/archive/0002-recursive-projection-levels.md) — archived: root/nested selection parity
- [`../architecture/proposals/archive/0003-load-graph-and-schema-as-place.md`](../architecture/proposals/archive/0003-load-graph-and-schema-as-place.md) — archived implementation history for the fetch/path split

This document is the living model. Decisions and open proposals above are background.

---

## What it is

`RepresentationSchema` is the structure-only graph for one representation shape (root or nested related branch). It answers:

1. **Path** — which keys appear on the object/array, in order  
2. **Provenance** — how those paths map to collections/fields (and nested related schemas) for Session sync/adoption  

It is separate from:

| Concern | Owner |
|---|---|
| Table/column/relation metadata | Definition `Collection` |
| Authoring + fetch (SQL, JOIN/SEPARATE, INTERNAL/SQL_ONLY) | `SelectQuery` / `SelectionList` / `LoadBranch` |
| Instance tracking | `TrackedRepresentation` |
| Hydration naming only | Mapper |

Query may import `RepresentationSchema` as the intentional path boundary (no separate `ProjectionLayout`). Fetch tags stay on Query.

The necessary path vs fetch split (read steps R2–R3, write step W2) is in [`../read-write.md`](../read-write.md).

---

## Path as index (spine)

Every entry has a local name. Objects keep the current occurrence. Relations start another schema level. The schema indexes grouped fields by their full path within the level, such as `membership.position`.

```text
RepresentationSchema
  collection
  nodes[path] → RepresentationFieldSchema
              → RepresentationRelationSchema → nested RepresentationSchema
              → RepresentationExpressionSchema
              → ObjectNode → named children
              → ComputedNode
```

### Membership occurrences

An intermediate record exposed by a relation contributes ordinary field nodes and implicit identity fields. Its source path is local to the item. Use the field's source binding to find the record. The loader attaches a `ResultOccurrence` to the owner when the item needs additional records. The occurrence points to the shared destination, so nested reads and target identity are reused. See [membership fields](../query/relation-loading.md#membership-fields).

### Computed nodes

`getNodes()` exposes the ordered children. A query compiles and seals each level. Reopening the schema preserves the nodes. Passing children to the constructor seals the entire tree. The one-argument constructor stays mutable for incremental assembly until sealed.

Pass an immutable implementation of `ON\Data\Schema\ComputedNode` to `select()` at the root or on a relation. Its `getPath()` names the output, `inputs()` lists logical fields on the current record and `evaluate(array $values)` receives only those inputs in canonical PHP. The read operation checks permissions for every input. Inputs stay private unless selected separately. Computed values are read-only and evaluated during assembly, so SQL ordering, filtering and streaming cannot refer to them.

### Named nodes

The schema itself is the root. Give it a built collection and its children. In this example the relation exposes `position` on the membership.

```php
use ON\Data\Schema\{ObjectNode, RelationNode, RepresentationSchema};

$schema = new RepresentationSchema($posts, [
    'id',
    'authorName' => 'author.name',
    'author' => ['name'],
    'tags' => [
        'name',
        'membership' => new ObjectNode(['rank' => 'position']),
    ],
]);

$rows = $runtime->query($schema)->fetchAll();
```

A string selects a logical field. A string key gives it an output name. A named child array selects a relation. `'author' => ['name']` is shorthand for `new RelationNode('author', ['name'])`. A relation definition from the same collection also works. Its cardinality determines whether each parent gets one object or a list. For row-dependent destinations, use a list of logical field paths such as `'subject' => ['author.name']`. Those selections are read-only and resolve for each encountered destination.

Use `FieldNode` to pass a field definition checked against its owner or to reuse a selection. `ObjectNode` can group fields, computations and other objects on the same item. Use a local name without dots for a grouped child. A group preserves each field's write policy.

Opening the same schema twice yields independent queries. Subsequent `select()` calls obey the usual query rules and leave the original schema unchanged.

`getNodes()` returns the ordered shape. `getBindings()` indexes every bound node in this level. Query assembly, sync and reconciliation use the same `getGroupedPaths()` segments for object and array groups. A flat alias containing a dot stays a single key in arrays and objects. Access `as('membership.rank')` as `$item->{'membership.rank'}` on a `stdClass`. Use an explicit object node for `$item->membership->rank`. Use `$tags->select($tags->position->as('rank'))` to alias an exposed field in a query, or `'rank' => new FieldNode('position')` in a named child map. The bound field at `$schema->getRelation('tags')->getRelatedSchema()->getField('membership.rank')` belongs to post_tags. Changing the group name leaves the source path unchanged. See the [round-trip tests](../../tests/ORM/Persistence/RelationFieldTest.php).

### Rules

| Rule | Detail |
|---|---|
| Path = result key | e.g. `name`, `posts`, `lineTotal`, `authorName` — property/key on this level’s payload |
| Uniqueness | A path exists in **at most one** of fields / relations / expressions |
| Order | `paths[]` preserves insertion / compile order |
| Flat related data | Path is the alias (`authorName`); provenance uses `sourcePath` (e.g. `['author']`) — **path index ≠ source path** |
| Nested data | Relation path `posts` → `getRelatedSchema()`; child fields are paths on that nested schema (`title`), not `posts.title` on the parent |
| `star` / `all()` | **Expand** to concrete Public field paths at compile — never store `"*"` as a path |
| Expressions | Path **requires** `->as('…')`. No library default alias for now; unaliased expressions are not schema paths |
| Aggregates like `count(*)` | Same: public path is the alias we assign in the library API, not a DB-invented label |

### Path filters (direction)

Keep `getPaths()` as the **full ordered universe** (collision + inspection of everything on the schema, including Implicit).

Prefer **filter helpers** (SelectionList-style), not overloading `getPaths()`:

| Helper | Meaning |
|---|---|
| `getPaths()` | All paths (fields + relations + expressions), ordered |
| `getPublicScalarPaths()` | Public fields + expressions (assemble), path order |
| `getImplicitScalarPaths()` | Implicit field paths (PK backfill), field order |
| `getFields()` / `getRelations()` / `getExpressions()` | By kind |
| `getPublicFields()` / `getImplicitFields()` / `getFieldsByRole()` | Fields by `RepresentationFieldRole` |
| `getFieldPathsByRole()` | Field paths by role (no expressions / relations) |
| `filterFields($predicate)` | Custom field subset |
| `getWritableFieldSchemas()` / `getReadOnlyFieldSchemas()` | By writability |
| `getFlatFieldPaths()` | Public fields with non-empty `sourcePath` |

Do **not** make `getPaths()` mean “public only”; that loses the Implicit/collision universe. Call sites should use the helpers above instead of looping `getFields()` / `getPaths()` and checking `isPublic()` / `isImplicit()`.

---

## Field roles (`RepresentationFieldRole`)

Converges durable selection **meaning**, not Query fetch tags.

| Role | Meaning | Public path? |
|---|---|---|
| **Public** | Authored / user-facing path | Yes |
| **Implicit** | Not authored path; on schema for adoption/tracking (e.g. PK backfill) | No |

- Selected `$q->id` → **Public** (even though it is a PK)  
- Compiler PK backfill when `id` was not selected → **Implicit**  
- Do **not** infer role from “is in collection primary key” alone  

Expressions have no role enum: they are always non-writable paths (public scalars when present). Sync ignores expression paths.

`skipWhenMissing` is sync/adoption **source-record** presence, not a substitute for Public vs Implicit, and not Session PATCH. Own-level fields (`sourcePath []`) require the source record when attaching state. Fields with a related `sourcePath` skip when that related record is absent (LEFT JOIN / null belongs-to). Override with `withSkipWhenMissing()`. Omitted properties on a DTO are a separate `update` PATCH rule — see [`session-save-api.md`](./session-save-api.md).

---

## Schema kinds

### Field

Maps a path → collection field + `sourcePath` + writability + role.

```text
id          → users.id, sourcePath [], Public or Implicit
companyName → companies.name, sourcePath [company], Public
```

### Relation

A path identifies its owner collection, relation name and nested `RepresentationSchema` or deferred destination fields. A reusable schema describes the shape. Each read determines coverage using the executing relation and active scopes. Each tracked object keeps the coverage it saw in its relation baseline. External adoption cannot inherit evidence from a previous query.

```text
posts → users.posts MANY → related schema (post item shape)
```

### Expression

Maps a path → `ValueExpressionInterface` (aliased). Always read-only for Session.

```text
lineTotal → expression AST, path lineTotal
```

---

## Attachment

`RepresentationAdoptionEngine::attach()` binds declared sources for inbound Create and Patch and walks the related objects using their schemas. Nested objects get their own representation state. Flat related fields bind additional records on the same representation.

For a writable query, `WritableProjectionHydrator` binds sources using the assembled row and its identity overlay, including hidden source IDs such as `company.id`. It tracks the returned objects and registers loaded relation membership and completeness. Tracking requires a fetched root identity.

Writable prepare captures the schema for the fetch. Hydration reads each source's primary key from its bound paths, including implicit paths such as `company.id`.

---

## Query compile and assemble

### Compile (`SelectQuery::projection()` / fetch schema)

- FieldRefs → Public field schemas (aliases as paths; flats get `sourcePath`)  
- Aliased non-field selections → expression schemas  
- Relation selections → relation schemas with recursive children or a deferred destination selection
- Missing PKs for each source → Implicit field schemas  
- Star/default → expand to Public fields  

### Reopen a projection

`query($schema)` and `DataRuntime::query($schema)` build a fresh query from the projection shape. The new query starts with default load strategies and empty filters, ordering, and pagination. Nested expressions can reference their original query level and its ancestors. Hidden relation paths retain their promoted output.

Reopening applies the new execution's scopes. Explicit relation `where`, `limit` and `offset` require the original query template because the shape omits those constraints. Reopening also rejects relation path aliases and custom write or missing-value rules that a query projection cannot express.

### Assemble (path-first)

**Schema is the path base.** When `SelectQuery::needsRowAssemble()` is true
(selected relations, computed nodes, or writable flat related projections needing hidden source
identities), `beginFetch()` compiles a `RepresentationSchema` via
`projection()` and `RelationOutputProcessor` writes public scalars via
`getPublicScalarPaths()` and, when writable (`$includeIdentity`), identity
overlay keys via `getImplicitScalarPaths()` plus each source's
`getPrimaryKeyPaths()`.
Writable `prepare()` compiles the schema from the execution query and passes it
to assembly. `FetchMapping` binds schema scalar paths and loader-required fields
to SQL column aliases. Before loaders run, each selected origin supplies the owner's correlation and resolution fields and the fixed destination's identity and incoming keys. Loaders add strategy-specific requirements through `requireFields()`.
Hidden source primary keys are Implicit fields with source-qualified paths
(`company.id`) when they would collide with root `id`; read-only relation loads
skip planning implicit identity fields, while writable fetches place them on the
identity overlay rather than the public row.

Read-only queries without selected relations or computed nodes (including plain own-field,
aliased, and flat reads) and writable queries without selected relations or flat
related projections or computations skip assembly. Plain read-only queries also skip schema compilation.

### `forPrimaryKey()`

Builds a schema whose Public paths are the primary-key fields. That schema **is** the representation (key-only object). Those paths are Public, not Implicit — Implicit is for backfill onto a larger shape.

---

## Model boundaries (unchanged intent)

### Definition tree

What can exist: collections, fields, relations, keys, storage names.

### Query graph

What was requested to read/fetch: selections, tags, load options, strategies. Compiles **into** representation schemas; is not itself the durable path model.

### Mapper

Shape conversion only; not persistence provenance.

---

## Runtime: state, sync, adoption

### TrackedRepresentation

Binds a schema to one object instance through concrete records keyed by source path and baseline values keyed by field path. Multiple instances may share one schema.

### Sync

- Scalar sync: writable **field** schemas with bound records
- Relation sync: relation schemas only  
- Expression paths: ignored  

The session captures edits during `flush()`. Use `adopt()` to attach an existing representation by identity. The session checks scalar aliases and source identities before accepting the graph.

### Writable results

`WritableProjectionHydrator` binds sources using the prepared schema and observed row identities. An absent optional join can produce null fields. A related value with no row identity cannot establish a writable binding. A failed adoption releases its provisional attachments so that the caller can correct and retry.

See the [session guide](v2.md#public-runtime) and [projection tests](../../tests/ORM/Query/WritableProjectionHydratorTest.php).

## Non-goals

- Automatic relation inference from objects/mapper  
- Array root sync  
- Cascade / orphan policies in the schema type  
- SQL generation or transactions on the schema  
- A parallel `BindingTree` / `QueryPlan` type beside `RepresentationSchema`  
- Storing `"*"` or DB-default expression labels as paths  
- Sharing `SelectionList` as the schema store

Keep `RepresentationSchema` as the graph/branch class; path is the index.
