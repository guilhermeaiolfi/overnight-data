# Proposal 0004 — Representation nodes and their sources

**Status** — The sketches illustrate responsibilities. Earlier repeated-target coverage required selecting an exposed field. [OrderProductsTest](../../../tests/ORM/Persistence/OrderProductsTest.php) also covers keyed items with only destination fields and the distinct-target behavior of unkeyed links. See the [representation schema](../../orm/representation-schema.md), [order item fields](../../query/relation-loading.md#order-item-fields) and [deferred selections](../../query/relation-loading.md#morphto) for the implemented API.

## The decision

**The selection says what the caller wants. The relation explains where the data comes from. The compiler builds the representation.**

`RepresentationSchema` describes one tree of composable nodes, including the root and individual fields. Each node can reference the sources of its values. Following those references reveals the structural dependencies needed to produce the result. A relation author describes the mapping once.

Definitions already describe the structural part. A `RelationSchema` describes one oriented link between two real collections using logical fields. A `RecordStore` holds the records known to a session. Neither needs to contain a second copy of the public object tree.

## Start with a caller asking for one field

```php
$query->select('id', 'title');
$query->tags->select('name');
```

Suppose tags also have a description and a creator. Only the name is requested. The relation must supply enough information to reach each tag. The compiler can include keys for correlation and identity without exposing them or following the creator.

```json
{
  "id": 1,
  "title": "Hello",
  "tags": [{"name": "PHP"}, {"name": "Database"}]
}
```

Here are two views of that one mapping.

```text
Structural dependencies derived from the sources

posts ── MANY ──► post_tags ── SINGLE ──► tags
  id          postId     tagId             id

Representation tree

RepresentationSchema             anchored at posts
├── id      FieldNode            posts.id
├── title   FieldNode            posts.title
└── tags    RelationNode         one item per selected link
    └── name  FieldNode          tags.name
```

The first link comes from the M2M declaration. The second comes from the exact target relation on the pivot. Both foreign keys live on the pivot. The final link is singular while the presented result is a list. This distinction also works in the opposite direction for `FirstOfMany`, which selects one result from a structural many.

The loader can read the pivot and tag together. The store keeps post, pivot and tag as distinct records. Assembly can go directly from those records and the selected links to the public result. There is no need to build a nested array of pivot rows and then unwrap it.

## A node describes shape. A source identifies an occurrence.

Imagine two posts that share tag 10. Its name is the same on both. Its position is 1 on one post and 4 on the other. A single displayed item can draw values from both the tag and the link to that post.

| Presented path | Origin for this item | Meaning of an allowed edit |
| --- | --- | --- |
| `tags[].name` | `tags.name` | Edit the shared tag |
| `tags[].position` | `post_tags.position` | Edit the link to this post |
| `tags[]` | The selected link from this post | Ask the relation planner to add or remove a link |

This illustrates provenance. It does not introduce a public pivot-editing API or grant write permission. The relation must explicitly expose any pivot field. An internally generated collection stays internal.

A source needs more than a collection name. For example, `createdBy` and `approvedBy` may both point to users. They remain distinct occurrences even when they resolve to the same record. Likewise, a repeated target must retain the correct incoming link. A global lookup by tag ID loses that distinction.

This reusable schema selects a flattened author name and an exposed pivot field. Each relation supplies its own sources.

```php
$schema = new RepresentationSchema($posts, [
    'id',
    'title',
    'authorName' => 'author.name',
    'tags' => ['name', 'position'],
]);
```

The collection's iteration source and the default source for fields inside each item can differ. This matters even when the only requested field is `name`. The compiler must retain the association between each link and its target. Filtering, distinctness, ordering and pagination determine which occurrences actually appear.

The reverse is also useful. An object named `metadata` could group `posts.createdAt` and `posts.updatedAt` without introducing any new structural link. An alias such as `writer` belongs to the placement of a child in its parent. It leaves the underlying relation identity intact.

## How a relation contributes

The extension point answers **“Where do the values for this selection come from?”** A direct relation normally supplies its own link and inherits the common implementation. A more complex relation can compose sources, designate the default source for nested selections, and map individual fields to other sources.

For example, suppose the relation from each order item to its product is named `product`. The application asks for three values.

```php
$orders->products->select(
    'name',
    'quantity',
    $orders->products->manufacturer->name->as('manufacturerName'),
);

$item = $orders->projection()->getRelation('products')->getRelatedSchema();
$item->getField('quantity')->getSourcePath();         // []
$item->getField('name')->getSourcePath();             // ['product']
$item->getField('manufacturerName')->getSourcePath(); // ['product', 'manufacturer']
```

The first link reaches each order item. Its `quantity` is already there. The products relation resolves `manufacturer` on the product before resolving `name` on the manufacturer. A nested manufacturer selection uses the same links. A renamed or private link comes from the definition. No caller has to guess its name.

```php
$products = $orders->getCollection()->getRelation('products');
$products->resolveMember('quantity')->writable; // false unless explicitly enabled
$products->resolveMember('manufacturer')->via; // the actual link to the product
```

A definition resolves one member at a time. It receives no query. [RepresentationSource](../../../src/Schema/RepresentationSource.php) groups the fields of the same record within one selection. The item can have zero selected fields. Its private identity travels with the fetched item, so a product property called `slot` can never be mistaken for the order item's slot.

## Nodes as extension classes

Use classes so an extension can supply new behavior through a common protocol. The initial vocabulary could include the following.

| Node | Responsibility |
| --- | --- |
| Root or object | Group named children into a result or nested object |
| Collection | Iterate a selected set of occurrences in observed order |
| Field | Bind a scalar to a logical field on a source |
| Expression | Expose a selected expression with its alias and dependencies |
| Computed, aggregate or custom | Describe additional value semantics and the inputs they need |

Fields are first-class nodes. A computed value can depend on hidden inputs, a nested object can group unrelated fields, and a flattened field can reach across several sources. Expressions and computed values are read-only unless an explicit write mapping defines unambiguous behavior.

Keep the mandatory contract small. Child traversal alone cannot explain how a custom leaf contributes dependencies or produces a value. Prototype a third-party node to decide how those operations are supplied, directly or through registered handlers. Avoid a central switch over concrete classes. A field should not have to implement collection iteration, and an object need not own a database collection.

Compile with a builder if useful, then keep the reusable description immutable. Runtime records, selected members, user-specific authorization results and write baselines belong to the execution or session.

## Compilation and execution

1. Resolve the requested paths, aliases and public defaults. Preserve collision checks at every level.
2. Ask each selected relation for the appropriate origins. Bind selected fields and nested nodes relative to those origins.
3. Walk dependencies recursively, including iteration sources, identity keys, paired fields, discriminator values and hidden expression inputs. Track dependencies even for an empty public field list. Validate cycles in implicit expansion while allowing finite, explicit self-relation paths.
4. Give the resulting requirements to the loading runtime. Loaders can add dependencies for their execution strategies, policies and filters. Keep compilation independent of a running loader so neither needs to start the other recursively.
5. Execute with joins, separate batches or specialized plans. A four-link path does not prescribe four SQL statements. Preserve tenant boundaries, scopes, composite keys, per-owner pagination and distinctness.
6. Assemble the selected shape. Writable results publish records, observations and projection tracking atomically. Plain arrays and ordinary DTOs require no persistent tracking.

The [historical distinction between fetching and placement](../decisions/0002-fetch-loadbranch-vs-place-schema.md) still applies. A `LoadBranch` belongs to one execution. The schema describes where a value is presented and where it comes from.

### Arbitrary depth and Morph

A flattened `authorCountry` object could reach `author → company → address → country`. Only the selected country fields appear. Resolve each step relative to the preceding source. There is no global depth setting. If a path crosses several collections, define grouping, flattening and duplicate handling explicitly before inferring a public shape.

For `comments.commentable.author.company.country.name`, the destination of `commentable` may depend on each comment. Retain the unresolved suffix and the inputs required by the resolver. During execution, resolve destinations, group compatible references, and bind the remaining selection for each destination under its own policies. Keep this specialization local to the execution.

For comments referencing posts 10 and 11 and video 10, the first level can use one comment query and one batch per destination. Equal IDs in different collections remain distinct. Deeper selections can require more batches. No exhaustive list of possible destinations or database lookup at definition build time is required.

Both fluent queries and reusable schemas support deferred logical paths. A missing field on an encountered destination raises `RelationLoaderException`. The default selection uses each destination's visible fields. Deferred selections remain read-only.

## What the record index cannot tell us

Suppose `images` returned 14, 15 and 16. A second selection, `latestImage`, returned only 16. Another projection requested a filtered page and received no rows.

The store can share the same image records. Each selection still needs its own observed members, order, empty result and coverage, keyed by owner and path. Writable projections retain the baseline they actually saw. A complete record index alone cannot reproduce a filtered page or establish which image won a derived selection.

In-memory navigation should use the same origins, including a minimal mapping when there is no explicit selection. Follow ordinary links through the shared indexes. Insufficient evidence stays partial or unknown. Never silently promote an incomplete selection to a full replacement. If the winner disappears, choosing a reload policy is a separate decision.

## What writes can reuse

Field provenance identifies the record that owns a value. Relation planners still decide how to apply changes to the list. Removing a tag from a post may delete a pivot. Editing the name may update a shared tag. A derived selection can stay read-only even when its underlying records are otherwise writable.

`adopt()` establishes a baseline without requesting a write. The session records intentions and compares participating representations with their own baselines. Preserve edits made after a replacement, policy checks, transactional guards and reconciliation after confirmation. A failed load or flush must leave existing references and baselines usable for a retry.

## What we learned from Cycle

Cycle's [loader tree](https://github.com/cycle/orm/blob/2.x/src/Select/AbstractLoader.php) composes parser nodes for joined and separately loaded results. Its [M2M loader](https://github.com/cycle/orm/blob/2.x/src/Select/Loader/ManyToManyLoader.php) nests the target under a pivot, and [relation hydration](https://github.com/cycle/orm/blob/2.x/src/Relation/ManyToMany.php) associates targets with pivots. Its [Morph loader](https://github.com/cycle/orm/blob/2.x/src/Select/Loader/Morphed/BelongsToMorphedLoader.php) illustrates deferred binding.

Borrow composition and deferred resolution. In ON Data, definitions already describe links and records already preserve identities. Let the public shape refer to those sources directly. This keeps the intermediate pivot available for identity and writes without introducing a reserved output key or a parallel parser data store.

## Implemented decisions

- `RepresentationSchema` is the root. Named arrays and `RelationSelection` select either cardinality. Logical names and field aliases use the same source resolution. Dotted aliases stay literal.
- [Opening a reusable schema](./0001-representation-schema-as-reusable-model.md) gives a query its initial projection. Later selections leave the original tree unchanged. Plain field queries retain the direct execution path.
- [Coverage](../../../tests/Query/Schema/RepresentationSchemaReopenTest.php) belongs to the execution and the tracked object. Reopening evaluates the current scopes. Explicit relation filters and pagination require the original query since the projection omits their constraints.
- [Keyed items](../../../tests/ORM/Persistence/RelationFieldTest.php) retain their individual identities through edits, detachment, replacement and reconciliation. Pivot fields require explicit write permission.
- [Deferred selections](../../../tests/Query/MorphToTest.php) support scoped paths through several levels, grouped by destination.
- A field request can be reused in different collections. The schema resolves it to a `FieldNode` with a known source and write policy. Traversing an `ObjectNode` and looking up a grouped field by path return the same node. Relation and expression lookups return `RelationNode` and `ExpressionNode`.

## Structural selection update

The compiler uses `ResolvedMember::via` for both field and relation selection. A schema level retains the incoming definition and the relative path to its represented record. `RelationPath` remains responsible for structural validation, key dependencies and restricted navigation. It also preserves private links and repeated roles in self-relations. `LoadBranch` keeps execution state. The reusable nodes contain no observed rows, coverage or SQL aliases.

## Decisions after implementation

**Keep structural validation in one place.** The steps in `RelationPath` are the actual relation definitions. The path checks that adjacent links connect, rejects implicit cycles, supplies key pairs and limits in-memory navigation when a filter or ordering matters. Removing it would move those checks into several callers. The loader still chooses joins, correlation, ordering and batching. The write planner decides what an edit means.

**Resolve a deferred suffix when its inputs arrive.** A resolver declares the logical fields it needs. A row-dependent singular relation groups compatible references by destination and key pairing and resolves the remaining names under each destination's policies. Explicitly selecting a missing name fails. These projections remain read-only. See [deferred resolution](../../query/relation-loading.md#morphto).

**Reuse unchanged projections.** DTO reflection, named schemas and fluent calls feed the same field and relation binding rules. A query opened from a resolved schema can reuse unchanged levels and independently extend its selection. Expressions must be rebound and authorization runs on each fetch. The original query is required for relation filters and pages. `ObjectSelection` groups properties and `RelationSelection` names a relation request before its children have a context.

**Keep the selected order separate from record identity.** Two keyed order items can reference the same product. Selecting only its name still returns both. A multiplying SQL join cannot consume extra positions in the page. A shared product edit applies to both results. A quantity edit or an exact detach applies to one identified item. An unkeyed link yields distinct destinations and cannot support an exact row edit without sufficient uniqueness. See the [order tests](../../../tests/ORM/Persistence/OrderProductsTest.php) and [custom loader tests](../../../tests/ORM/Query/OccurrenceLoaderTest.php).

**Publish only after successful mapping.** Each writable `FetchedRow` carries canonical values by logical source plus the selected children. The session combines those values with loader observations in a `ReadBatch`. The order, shared product and two order items are four records. Attachments and coverage publish in the same atomic operation. A constructor can turn `'007'` into `'REF-007'` while the confirmed record keeps `'007'`. The object's baseline uses `'REF-007'`, so an unchanged flush issues no update. External adoption only establishes identity and baselines. Plain reads and streams require no session publication.

## Remaining extension question

An arbitrary third-party node that introduces new dependencies and computes its own output still needs a concrete use case. The existing computed node handles declared scalar inputs. A general extension protocol would need to cover authorization, hidden inputs and output placement together.
