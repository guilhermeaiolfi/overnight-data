# Representation schemas

## What it is

`RepresentationSchema` is the structure-only graph for one representation shape (root or nested related branch). It answers:

1. **Path** — which keys appear on the object/array, in order  
2. **Provenance** — how those paths map to collections/fields (and nested related schemas) for Session sync/adoption  

## Result paths

Every entry has a local name. Objects keep the current occurrence. Relations start another schema level. The schema indexes grouped fields by their full path within the level, such as `line.quantity`.

```text
RepresentationSchema
  collection
  nodes[path] → FieldNode
              → RelationNode → nested RepresentationSchema
              → DeferredRelationNode → deferred logical paths (row-dependent / MorphTo)
              → ExpressionNode
              → ObjectNode → named children
              → ComputedNode
```

### Iteration and represented records

A schema level describes the object being presented. Its sources start at the record that identifies one item. In a direct relation these are the same record. For `orders.products`, the first link reaches `order_items` and the next reaches the product. The output still contains only `products[]`. See [order item fields](../query/relation-loading.md#order-item-fields).

### Which row a flat edit updates

Suppose a writable product query selects `manufacturer.city.country.name` as `origin`. The query follows the full path to find the country. `RepresentationSchema` describes that path, and `RecordRepresentation::getSourceFor('origin')` identifies the country that supplied the value for this product.

If the query matched country 30, editing `origin` targets country 30, even if another writer redirects the city to country 31 before `flush()`. The edit changes the shared country's name. The session does not repeat the join to choose a new target or verify that the original path still exists. Normal write permissions and scopes still apply. If the join matched no country, there is no row to update. Finding both endpoints independently in the store cannot establish a link.

A flat selection does not guarantee that every intermediate record is available for in-memory navigation or that a relation was loaded completely. Load the relation explicitly when you need its members. Keep intermediate records when they supply selected fields or computation inputs, identify distinct occurrences such as two order items for one product, or establish membership for a relation operation.

Revisit full path retention if a feature needs to reconstruct the exact links seen at fetch time. Retaining those links cannot prove that they still exist at write time. A write that requires current membership must enforce that condition in the database.

### Composable selections and computed values

`getNodes()` exposes the ordered children. Queries and DTOs compile and lock each level, including relations that use default fields. When a newly added child supplies extra declared fields, tracking extends a separate copy and preserves its groups and computations. Reopening the schema preserves the nodes. Passing children to the constructor locks the entire tree. The one-argument constructor stays mutable for incremental assembly until locked.

Use `ON\Data\Schema\SelectionInterface` to define an application projection.

```php
interface SelectionInterface
{
    /** @return list<RepresentationNodeInterface> */
    public function resolve(SelectionContext $context): array;
}
```

`SelectionContext` exposes `getCollection()`, `getOrigin()`, `field($source, as: ...)`, `object($name, $children)`, `relation($relation, $children, as: ...)`, and `computed($computed)` scoped to the active collection, relation origin, group prefix, and optional caller alias. Build every node through this context. It verifies the binding and rejects duplicate paths. A request can return zero or more nodes in order. An aliased request must return exactly one.

Selection resolution finishes when the request has produced its nodes. For example, selecting a polymorphic relation produces a **deferred relation node** bound to the parent definition. When a read encounters a post or a video, the loader resolves the fields against that destination and applies its access checks. The parent schema stays unchanged.

For PHP computed values, extend `abstract readonly class ON\Data\Schema\Computed` (which implements `SelectionInterface` via `$context->computed($this)`). Declare `name()`, `inputs()` (a list of logical field specs or a map of evaluator keys to logical field specs, including exposed relation fields and flat to-one paths), and `get(array $values): mixed`. All inputs are fetched privately and authorized before evaluation; inputs are never exposed publicly unless selected separately.

When calling `Session::load()` with a DTO that already contains a writable computed value, supply every input in that confirmed row. An incomplete row fails atomically, even if the session has seen the missing field before. Use `adopt()` to establish a baseline from the DTO itself. A grouped writable computation can supply an update identity just like a top-level one.

To make a computed value writable, define a public `set(mixed $value): array` method on the concrete `Computed` subclass returning logical field assignments (and optionally override `outputs()`, which defaults to `array_values($this->inputs())`). `set()` presence and signature are validated once at compilation time. The schema exposes bound PHP assignments. ORM checks for conflicting aliases before converting them and validates declared outputs, writability and permissions.

During `Session::flush()`, an untouched computed property skips `set()`. Replacing an object with a distinct instance calls the pure setter once, even if both objects describe the same value. Only outputs whose canonical storage values differ from their confirmed fields produce SQL. This also lets a setter observe a timezone change at the same instant. After commit the session preserves edits made while a write was in progress.

On attachment with unconfirmed output fields (for example, adoption), the ORM calls `set()` once to remember the initial assignments. With confirmed outputs, an untouched value needs no setter call.

Prefer immutable computed values and inputs (scalars, `null`, `UnitEnum`, arrays, `DateTimeImmutable`, or `readonly` value objects); in-place mutation of mutable objects is not tracked. Detached reads need no baseline.

Keep `get()` pure and return immutable values. Query materializes the selected PHP fields and evaluates the getter once per occurrence before DTO mapping. Repeated `RecordRepresentation::get()` calls read that materialized value. Independent occurrences can share a record while keeping separate PHP objects.

```php
final readonly class Total extends Computed
{
    public function name(): string
    {
        return 'total';
    }

    public function inputs(): array
    {
        return ['amount', 'currency'];
    }

    public function get(array $values): Money
    {
        return new Money($values['amount'], $values['currency']);
    }

    public function set(Money $money): array
    {
        return ['amount' => $money->amount, 'currency' => $money->currency];
    }
}
```

Keep `get()` and `set()` pure. When attaching an object without confirmed output values, such as during adoption, the session calls `set()` once to isolate the original logical assignments without treating adopted values as database facts.

A managed query retains the identity of flat sources used by a computation even when it selects no public field on that source. For example, a setter for `['author.name']` can update the matched author through that path. A missing author provides no identity for a write.

Read-only `Computed` classes (without `set()`) remain read-only presentation values. Detached `iterate()` evaluates PHP computations once per consumed row. SQL ordering, filtering and derived query columns cannot refer to PHP outputs.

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

Use `new ObjectSelection('line', 'name', units: 'quantity')` to group fields from both records. The group's `children['units']` is the same node as `getField('line.units')`. A dotted output alias such as `as('line.units')` compiles directly into the same `ObjectNode` structure (all record-level value nodes implement `ValueNodeInterface`, which extends `RepresentationNodeInterface`). Presentation groups cannot nest relations or use the name of a declared relation or registered relation alias at the same level. The field remains addressable by its full path in the schema, and reopening a schema rebuilds the query from the semantic node tree without depending on the original selection syntax.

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

`getSourceLinks()` returns the corresponding relation definitions, including private links. For explicitly loaded relations, follow the first link of `$relation` once per order, then follow each field's links from each returned item. `RecordStore::followPath()` across the whole chain yields distinct destinations and cannot reconstruct repeated items. Path names are local to a schema level. A private target edge can be named `products` or a declared edge can be named `sku`. Neither becomes a public property.

`getSelectionPath()` gives the logical references from the represented product. It returns `[]` for `name`, `['manufacturer']` for the flat manufacturer name and `null` for an intermediate field. Query reopening and flat write intents use these logical references. Tracking keys records by structural path. The represented source is available at `$item->getSource($item->getRepresentedPath())`.

Two rows with different slots for product 10 yield two objects even if the query selects only `name`. Their `rootRecord()` is the same product. Their `occurrence` records differ. `recordForField($item->getField('units'))` returns the order item. Exposed fields require selection on their own relation and explicit permission for writes.

### Inside the schema

Use logical names or field definitions for fields. `RelationSelection`, `ObjectSelection`, `Computed`, and custom `SelectionInterface` classes describe composable projection requests resolved into concrete engine nodes (`FieldNode`, `ComputedNode`, `ObjectNode`, `RelationNode`, `DeferredRelationNode`). `getNodes()` returns selected top-level public children in presentation order. Selecting only `products.name` leaves just `name` in the child tree. `getNodes(flatten: true, includeImplicit: true)` also indexes grouped descendants and implicit identity fields used for tracking. Use `getRelation('author')->getRelatedSchema()->getField('name')` to inspect an unaliased `author.name` selection. For a presentation group such as `details.writer`, use `getField('details.writer')` on the current schema.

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

### Inspecting paths

| Helper | Meaning |
|---|---|
| `get($path)` / `find($path)` / `hasPath($path)` | Lookup any node by path (`get()` throws when missing; `find()` walks `ObjectNode` children directly when uncached) |
| `getNodes($flatten, $includeImplicit)` | Default returns top-level public children in presentation order; `flatten: true, includeImplicit: true` returns all nodes in preorder (groups before children) |
| `getFields(?$public, ?$writable)` | Path-keyed `array<string, FieldNode>` filter by public/implicit visibility and/or writability (cached for `public: true`) |
| `getRelations()` / `getExpressions()` / `getComputedNodes()` | Nodes by kind |
| `getGroupedPaths()` | List of nested public value paths on this level, excluding group containers and child relations |
| `getRootValues($properties)` | Extract writable root logical assignments (including decomposed writable `ComputedNode`s) |

Value nodes implement `ValueNodeInterface::getInputFields()`, and `ObjectNode::getDescendants()` yields nested descendants.

---

## Public vs. implicit fields

| Visibility | Method check | Public path? |
|---|---|---|
| **Public** (`public: true`) | `$field->isPublic()` | Yes |
| **Implicit** (`public: false`) | `$field->isImplicit()` | No |

- Selected `$q->id` → **Public** (even though it is a PK)
- Compiler PK backfill when `id` was not selected → **Implicit**
- Do **not** infer visibility from “is in collection primary key” alone

For flat aliases, inspect the source binding with `$schema->getSource(['company'])?->getBinding('id')`. Generated identity names are private and can change to avoid collisions.

Expressions have no visibility flag: they are always non-writable paths (public scalars when present). Sync ignores expression paths.

`skipWhenMissing` is sync/adoption **source-record** presence, not a substitute for Public vs Implicit, and not Session PATCH. Fields of the represented source require its record. Other sources may be absent during adoption, for example after a left join. Override with `withSkipWhenMissing()`. See [session writes](session.md#choosing-a-write-operation) for partial updates.

---

## Schema kinds

### Field

Maps a path → collection field + `sourcePath` + writability + role.

```text
id          → users.id, sourcePath [], Public or Implicit
companyName → companies.name, sourcePath [company], Public
```

### Relation

A fixed-destination `RelationNode` identifies its owner collection, relation name and nested `RepresentationSchema`. A row-dependent relation (such as `MorphTo`) compiles into a `DeferredRelationNode` carrying its deferred logical paths (`getDeferredPaths()`). A reusable schema describes the shape. Each read determines coverage using the executing relation and active scopes. Each tracked object keeps the coverage it saw in its relation baseline. External adoption cannot inherit evidence from a previous query.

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

Writable queries and `Session::adopt()` use the same attachment code to read the completed DTO graph, capture defaults and record each relation's order. The session keeps the resulting `RecordRepresentation` outside the DTO. Reordering mapped children in a constructor preserves the original sources. Changing a child's writable value in that constructor fails validation.

For a query, the fetched row supplies the original values and identities. A missing root key fails tracking even when the mapped object has an ID. An optional join with no related row contributes no record. A matched row with a null field confirms that null.

For adoption, supply a `RepresentationSchema` and optionally a key. Without an explicit key the session reads the identity from the object. Its initial properties form an edit baseline without confirming their values in the store. A composite key can bind a field alias even when the DTO omits that property. The binding identifies the source and leaves the omitted value unreadable.

In `orders.products`, the product source answers `isRepresented()`. A manufacturer selected as `manufacturerName` answers `isFlat()`. The item source at `[]` can have no selected fields. Its primary key travels with the fetched item, outside the product's property bindings. An extra `slot` property cannot identify an order item during adoption. If products also declare a field called `slot`, a new child can supply it even when earlier products selected only `name`.

---

## Query projections

### Create a schema with `SelectQuery::getRepresentationSchema()`

`SelectQuery::getRepresentationSchema()` compiles and returns the query's resolved `RepresentationSchema` without executing any SQL:

- FieldRefs → Public field schemas (aliases as paths; flats get `sourcePath`)  
- Aliased non-field selections → expression schemas  
- Composable selections (`SelectionInterface`, `Computed`, `ObjectSelection`, `RelationSelection`) → resolved `FieldNode`, `ComputedNode`, `ObjectNode`, and relation contributions
- Relation selections → relation schemas with recursive children or a deferred destination selection
- Missing PKs for each source → Implicit field schemas  
- Star/default → expand to Public fields  

DTO inference turns public properties and mapper attributes into the same named selections accepted by the schema constructor. Each nested DTO uses the incoming relation to resolve its properties, including exposed fields. Fluent queries supply query references and aliases to the same field binder. The resolver fills in source identities as it finishes each level. A manually assembled schema still needs validation when reopened, even if locked.

### Reopen a projection

`query($schema)` and `DataRuntime::query($schema)` build a fresh query from the projection shape. The new query starts with default load strategies and empty filters, ordering, and pagination. Nested expressions can reference their original query level and its ancestors. Hidden relation paths retain their promoted output.

The locked projection supplies the initial selection. Each query owns its editable lists and relation references. This example opens a schema for users and their posts twice.

```php
$first = $runtime->query($schema);
$second = $runtime->query($schema);
$first->posts->reselect('title', 'published');
```

Only `$first` changes. Repeated `getRepresentationSchema()` calls can return the same locked instance.

Every execution checks the current read permissions and scopes. Explicit relation `where`, `limit` and `offset` require the original query template because the shape omits those constraints. Compiled relation aliases reopen under the same output names. Custom write or missing-value rules that a query cannot express still prevent reopening. Calling `getRepresentationSchema()` describes both read-only and writable shapes. Check `$schema->assertWritable()` when you need write eligibility. Query aliases of relations, row-dependent destinations, duplicate mappings of the same relation definition on one level, and children promoted through `hidden()` remain read-only (a single manually renamed relation on a schema remains writable). Promotion removes the owner from the output, so a write cannot identify the parent whose relation would change.

### `forPrimaryKey()` and `forDefaults()`

`forPrimaryKey()` builds a schema whose Public paths are the primary-key fields. That schema **is** the representation (key-only object). Those paths are Public, not Implicit — Implicit is for backfill onto a larger shape. `forDefaults()` builds a schema with all non-hidden collection fields via `FieldNode::defaults()` plus implicit identity fields.
