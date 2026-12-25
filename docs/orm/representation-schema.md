# ORM Representation Schema

Canonical spec for `RepresentationSchema`: durable **path + provenance** for a representation shape.

Related history (do not treat as competing specs):

- [`../architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md`](../architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md) — accepted: fetch (`LoadBranch`) vs schema paths
- [`../architecture/proposals/0001-representation-schema-as-reusable-model.md`](../architecture/proposals/0001-representation-schema-as-reusable-model.md) — reusable shape / `query($schema)` reopen (implemented)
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
| Selections and loading (SQL, JOIN/SEPARATE, INTERNAL/SQL_ONLY) | `SelectQuery` / `SelectionList` / `LoadBranch` |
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
  nodes[path] → FieldNode
              → RelationNode → nested RepresentationSchema
              → ExpressionNode
              → ObjectNode → named children
              → ComputedNode
```

### Membership occurrences

An intermediate record exposed by a relation contributes ordinary field nodes and implicit identity fields. Its source path is local to the item. Use the field's source binding to find the record. The loader attaches a `ResultOccurrence` to the owner when the item needs additional records. The occurrence points to the shared destination, so nested reads and target identity are reused. See [membership fields](../query/relation-loading.md#membership-fields).

### Computed nodes

`getNodes()` exposes the ordered children. Queries and DTOs compile and seal each level, including relations that use default fields. When a newly added child supplies extra declared fields, tracking extends a separate copy and preserves its groups and computations. Reopening the schema preserves the nodes. Passing children to the constructor seals the entire tree. The one-argument constructor stays mutable for incremental assembly until sealed.

Pass an immutable implementation of `ON\Data\Schema\ComputedNode` to `select()` at the root or on a relation. Its `getPath()` names the output, `inputs()` lists logical fields on the current record and `evaluate(array $values)` receives only those inputs in canonical PHP. The read operation checks permissions for every input. Inputs stay private unless selected separately. Computed values are read-only and evaluated during assembly, so SQL ordering, filtering and streaming cannot refer to them.

### Named nodes

Select the fields you want to display. In this example the relation exposes `position` from the membership.

```php
$schema = new RepresentationSchema($posts, [
    'id',
    'author' => ['name'],
    'tags' => ['name', 'rank' => 'position'],
]);

$rows = $runtime->query($schema)->fetchAll();
```

The equivalent fluent selection uses the same logical fields.

```php
$query = $runtime->query($posts);
$query->select('id');
$query->author->select('name');
$query->tags->select('name', $query->tags->position->as('rank'));
```

The library resolves each name where it appears. The two `name` fields belong to different collections. Inspect the resulting nodes when you need to know where a value comes from.

```php
$tags = $schema->getRelation('tags')->getRelatedSchema();
$rank = $tags->getField('rank');

$rank->getFieldName();      // position
$rank->getCollectionName(); // post_tags
$rank->isWritable();        // false unless the definition opted in
```

A field definition can be passed directly in a child map. The schema checks that it belongs to the expected collection. A named child array selects a relation, whose definition determines whether the result is one object or a list. For a row-dependent destination use a list of logical paths such as `'subject' => ['author.name']`. Those selections are read-only and resolve for each encountered destination.

Use `ObjectSelection` to group values on the same item. The object can mix fields from the target and its membership.

```php
$query->tags->select(new ObjectSelection('membership', 'name', rank: 'position'));
$tags = $query->projection()->getRelation('tags')->getRelatedSchema();
$group = $tags->getNodes()['membership'];
assert($group->children['rank'] === $tags->getField('membership.rank'));
```

A dotted alias such as `as('membership.rank')` stays a single key. Read it as `$item->{'membership.rank'}`. A grouped child uses a local name without dots and appears as `$item->membership->rank`.

Opening the same schema twice yields independent queries. Later `select()` calls leave the original schema unchanged.

### How an item refers to two records

Suppose posts 1 and 2 both use tag 10. Its name is PHP. The `post_tags` rows have positions 1 and 4. With `expose('position')` on the through definition, the same selection returns a different rank on each post.

```php
$tags = $query->tags;
$tags->select('name', $tags->position->as('rank'));
[$one, $two] = $query->to(stdClass::class)->writable($session)->fetchAll();
$first = $session->representations->trackedOf($one->tags[0]);
$second = $session->representations->trackedOf($two->tags[0]);
$rank = $first->schema->getField('rank');

assert($rank->getSourcePath() === $tags->getDefinition());
assert($first->rootRecord() === $second->rootRecord());
assert($first->recordForField($rank) === $first->occurrence);
assert($first->occurrence !== $second->occurrence);
```

The definition identifies the link that supplies `position`. The membership key identifies the row for each item. The record store uses `tags(id)` and `post_tags(postId, tagId)` in this example. An alias changes only the output property. Membership fields remain read-only unless explicitly exposed for writing.

A string source path starts at the current schema level and follows outgoing to-one relation names or aliases. For a tag item, `[]` means the tag and `['creator']` means its creator. The `post_tags` membership is already part of this occurrence. Its source is the incoming relation definition. Walking back through every post associated with a tag would lose the selected membership, including its slot if one post links the same tag multiple times.

Exposed fields must be selected at their own relation level. Even for a custom to-one relation, a flat selection of its exposed field would need both an outgoing path and an incoming link. The source model cannot represent that combination. Both schema and fluent selection reject it.

### Inside the schema

Use logical names or field definitions for fields. `RelationSelection` and `ObjectSelection` describe explicit relation and group requests. `getNodes()` returns resolved children in presentation order. `getBindings()` indexes those same nodes, including grouped descendants. Query assembly, synchronization and reconciliation share the segments in `getGroupedPaths()`. `ComputedNode` can serve in both places because its implementation already supplies the calculation and its inputs.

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
| `getWritableFieldSchemas()` | By writability |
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
