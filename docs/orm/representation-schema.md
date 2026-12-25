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

Every entry has a local name. Objects keep the current occurrence. Relations start another schema level. The schema indexes grouped fields by their full path within the level, such as `line.quantity`.

```text
RepresentationSchema
  collection
  nodes[path] → FieldNode
              → RelationNode → nested RepresentationSchema
              → ExpressionNode
              → ObjectNode → named children
              → ComputedNode
```

### Iteration and represented records

A schema level describes the object being presented. Its sources start at the record that identifies one item. In a direct relation these are the same record. For `orders.products`, the first link reaches `order_items` and the next reaches the product. The output still contains only `products[]`. See [order item fields](../query/relation-loading.md#order-item-fields).

### Computed nodes

`getNodes()` exposes the ordered children. Queries and DTOs compile and seal each level, including relations that use default fields. When a newly added child supplies extra declared fields, tracking extends a separate copy and preserves its groups and computations. Reopening the schema preserves the nodes. Passing children to the constructor seals the entire tree. The one-argument constructor stays mutable for incremental assembly until sealed.

Pass an immutable implementation of `ON\Data\Schema\ComputedNode` to `select()` at the root or on a relation. Its `getPath()` names the output, `inputs()` lists logical fields on the current record and `evaluate(array $values)` receives only those inputs in canonical PHP. The read operation checks permissions for every input. Inputs stay private unless selected separately. Computed values are read-only and evaluated during assembly, so SQL ordering, filtering and streaming cannot refer to them.

### Named nodes

Suppose `orders.products` exposes `order_items.quantity` and uses a link named `product` from each order item. This reusable shape and fluent selection request the same fields.

```php
$schema = new RepresentationSchema($orders, [
    'id',
    'products' => [
        'name',
        'units' => 'quantity',
        'manufacturerName' => 'manufacturer.name',
        'manufacturer' => ['name'],
    ],
]);

$query = $runtime->query($orders);
$query->select('id');
$products = $query->products;
$products->select('name', $products->quantity->as('units'),
    $products->manufacturer->name->as('manufacturerName'));
$products->manufacturer->select('name');
```

A field definition can also be passed directly in a child map. The compiler checks that it belongs to the expected source. Named arrays select a relation of either cardinality. For a row-dependent destination use a list of logical paths such as `'subject' => ['author.name']`. Those selections are read-only and resolve for each encountered destination.

Use `new ObjectSelection('line', 'name', units: 'quantity')` to group fields from both records. The group's `children['units']` is the same node as `getField('line.units')`. A dotted alias such as `as('line.units')` stays a single key, read as `$item->{'line.units'}`. Grouped fields use local names without dots, read as `$item->line->units`.

### How an item refers to two records

```php
$relation = $schema->getRelation('products');
$item = $relation->getRelatedSchema();
$item->getRepresentedPath();                          // ['product']
$item->getField('units')->getSourcePath();            // []
$item->getField('name')->getSourcePath();             // ['product']
$item->getRelation('manufacturer')->getSourcePath();  // ['product', 'manufacturer']
$item->getField('manufacturerName')->getSourcePath(); // ['product', 'manufacturer']
```

`getSourceLinks()` returns the corresponding relation definitions, including private links. Follow the first link of `$relation` once per order, then follow each field's links from each returned item. `RecordStore::followPath()` across the whole chain yields distinct destinations and cannot reconstruct repeated items. Path names are local to a schema level. A private target edge can be named `products` or a declared edge can be named `sku`. Neither becomes a public property.

`getSelectionPath()` gives the logical references from the represented product. It returns `[]` for `name`, `['manufacturer']` for the flat manufacturer name and `null` for an intermediate field. Query reopening and flat write intents use these logical references. Tracking keys records by structural path. The represented source is available at `$item->getSource($item->getRepresentedPath())`.

Two rows with different slots for product 10 yield two objects even if the query selects only `name`. Their `rootRecord()` is the same product. Their `occurrence` records differ. `recordForField($item->getField('units'))` returns the order item. Exposed fields require selection on their own relation and explicit permission for writes.

### Inside the schema

Use logical names or field definitions for fields. `RelationSelection` and `ObjectSelection` describe explicit relation and group requests. `getNodes()` returns selected children in presentation order. Selecting only `products.name` leaves just `name` in the child tree. `getBindings()` also indexes grouped descendants and implicit identity fields used for tracking. Query assembly, synchronization and reconciliation share the segments in `getGroupedPaths()`. `ComputedNode` can serve in both places because its implementation already supplies the calculation and its inputs.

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

`skipWhenMissing` is sync/adoption **source-record** presence, not a substitute for Public vs Implicit, and not Session PATCH. Fields of the represented source require its record. Other sources may be absent during adoption, for example after a left join. Override with `withSkipWhenMissing()`. Omitted properties on a DTO are a separate `update` PATCH rule — see [`session-save-api.md`](./session-save-api.md).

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

DTO inference turns public properties and mapper attributes into the same named selections accepted by the schema constructor. Each nested DTO uses the incoming relation to resolve its properties, including exposed fields. Fluent queries supply query references and aliases to the same field binder. The resolver fills in source identities as it finishes each level. A manually assembled schema still needs validation when reopened, even if sealed.

### Reopen a projection

`query($schema)` and `DataRuntime::query($schema)` build a fresh query from the projection shape. The new query starts with default load strategies and empty filters, ordering, and pagination. Nested expressions can reference their original query level and its ancestors. Hidden relation paths retain their promoted output.

The sealed projection supplies the initial selection. Each query owns its editable lists and relation references. This example opens a schema for users and their posts twice.

```php
$first = $runtime->query($schema);
$second = $runtime->query($schema);
$first->posts->select('title', 'published');
```

Only `$first` changes. Repeated `projection()` calls can return the same sealed instance. Each level compares its immutable selection items and the currently selected child nodes, including visibility and constraint requirements. Direct `getSelections()` edits count too. A changed child can reuse the parent's scalar bindings. Query copies rebind expressions to their new sources, including ancestor references. Plain scalar reads still skip schema assembly.

Every execution checks the current read permissions and scopes. Explicit relation `where`, `limit` and `offset` require the original query template because the shape omits those constraints. Reopening also rejects relation path aliases and custom write or missing-value rules that a query projection cannot express.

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
