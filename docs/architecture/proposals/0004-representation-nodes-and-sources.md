# Proposal 0004 — Representation nodes and their sources

**Status** — The five implementation examples below have regression coverage. The sketches illustrate responsibilities. See the [representation schema](../../orm/representation-schema.md), [membership fields](../../query/relation-loading.md#membership-fields) and [deferred selections](../../query/relation-loading.md#morphto) for the implemented API.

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

RootNode                         anchored at posts
├── id      FieldNode            posts.id
├── title   FieldNode            posts.title
└── tags    CollectionNode       one item per selected membership
    └── name  FieldNode          tags.name
```

The first link comes from the M2M declaration. The second comes from the exact target relation on the pivot. Both foreign keys live on the pivot. The final link is singular while the presented result is a list. This distinction also works in the opposite direction for `FirstOfMany`, which selects one result from a structural many.

The loader can read the pivot and tag together. The store keeps post, pivot and tag as distinct records. Assembly can go directly from those records and the observed membership to the public result. There is no need to build a nested array of pivot rows and then unwrap it.

## A node describes shape. A source identifies an occurrence.

Imagine two posts that share tag 10. Its name is the same on both. Its position is 1 on one post and 4 on the other. A single displayed item can draw values from both the tag and its membership.

| Presented path | Origin for this item | Meaning of an allowed edit |
| --- | --- | --- |
| `tags[].name` | `tags.name` | Edit the shared tag |
| `tags[].position` | `post_tags.position` | Edit this membership |
| `tags[]` membership | The selected link from this post | Ask the relation planner to add or remove a link |

This illustrates provenance. It does not introduce a public pivot-editing API or grant write permission. The relation must explicitly expose any pivot field. An internally generated collection stays internal.

A source needs more than a collection name. For example, `createdBy` and `approvedBy` may both point to users. They remain distinct occurrences even when they resolve to the same record. Likewise, a repeated target must retain the correct membership context. A global lookup by tag ID loses that distinction.

The following sketch shows the mapping the compiler could produce. It deliberately includes a flattened author and an explicitly mapped pivot position to illustrate composition. Callers still use the selection API.

```php
$posts = $sources->root($postsCollection);
$author = $posts->relation('author');
$pivot = $posts->follow($tagsRelation->resolveSchema());
$tag = $pivot->relation($tagsRelation->getThrough()->getTargetRelation());

$schema = new RepresentationSchema(
    new RootNode($posts, [
        'id' => new FieldNode($posts->field('id')),
        'title' => new FieldNode($posts->field('title')),
        'authorName' => new FieldNode($author->field('name')),
        'tags' => new CollectionNode($pivot, [
            'name' => new FieldNode($tag->field('name')),
            'position' => new FieldNode($pivot->field('position')),
        ]),
    ]),
);
```

The collection's iteration source and the default source for fields inside each item can differ. This matters even when the only requested field is `name`. The compiler must retain the association between each membership and its target. Filtering, distinctness, ordering and pagination determine which occurrences actually appear.

The reverse is also useful. An object named `metadata` could group `posts.createdAt` and `posts.updatedAt` without introducing any new structural link. An alias such as `writer` belongs to the placement of a child in its parent. It leaves the underlying relation identity intact.

## How a relation contributes

The extension point answers **“Where do the values for this selection come from?”** A direct relation normally supplies its own link and inherits the common implementation. A more complex relation can compose sources, designate the default source for nested selections, and map individual fields to other sources.

For illustration, an M2M contribution could express the following information.

```php
public function resolveOrigin(Source $owner): Origin
{
    $membership = $owner->follow($this->resolveSchema());
    $target = $membership->relation($this->getThrough()->getTargetRelation());

    return new Origin(items: $membership, fieldsFrom: $target);
}
```

Here `Source` and `Origin` are placeholders for the protocol. Explore evolving the existing [RepresentationSource](../../../src/Schema/RepresentationSource.php), which already groups bindings by collection and source path. Preserve its identity and alias semantics. Avoid adding a second source inventory.

- Construct source descriptions lazily. An available mapping for `createdBy.email` incurs no load until selected or required by another dependency.
- Resolve the exact relationship, especially for self-relations and multiple keys to the same collection. The target collection alone is ambiguous.
- Derive dependencies from the returned mapping. A separate `getRequiredRelations()` repeating the same path would allow the two descriptions to drift.
- Keep the extension independent of SQL, ORM sessions and query execution. An adapter or contract can expose the mapping without introducing a dependency from Definitions on a concrete compiler.
- Decide whether the contribution needs the selection as an argument. Prefer lazy source resolution when that suffices. A relation should never have to recreate the compiler's field selection logic.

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

The existing [fetch and placement distinction](../decisions/0002-fetch-loadbranch-vs-place-schema.md) still applies. A `LoadBranch` belongs to one execution. The schema describes where a value is presented and where it comes from.

### Arbitrary depth and Morph

A flattened `authorCountry` object could reach `author → company → address → country`. Only the selected country fields appear. Resolve each step relative to the preceding source. There is no global depth setting. If a path crosses several collections, define grouping, flattening and duplicate handling explicitly before inferring a public shape.

For `comments.commentable.author.company.country.name`, the destination of `commentable` may depend on each comment. Retain the unresolved suffix and the inputs required by the resolver. During execution, resolve destinations, group compatible references, and bind the remaining selection for each destination under its own policies. Keep this specialization local to the execution.

For comments referencing posts 10 and 11 and video 10, the first level can use one comment query and one batch per destination. Equal IDs in different collections remain distinct. Deeper selections can require more batches. No exhaustive list of possible destinations or database lookup at definition build time is required.

The existing Morph loader provides a starting point for grouped reads. Arbitrary nested selections through Morph are a design case here. Decide how to report a requested field missing on one destination, and how to handle destination-specific defaults, before promising a public API.

## What the record index cannot tell us

Suppose `images` returned 14, 15 and 16. A second selection, `latestImage`, returned only 16. Another projection requested a filtered page and received no rows.

The store can share the same image records. Each selection still needs its own observed members, order, empty result and coverage, keyed by owner and path. Writable projections retain the baseline they actually saw. A complete membership index alone cannot reproduce a filtered page or establish which image won a derived selection.

In-memory navigation should use the same origins, including a minimal mapping when there is no explicit selection. Follow ordinary links through the shared indexes. Insufficient evidence stays partial or unknown. Never silently promote an incomplete selection to a full replacement. If the winner disappears, choosing a reload policy is a separate decision.

## What writes can reuse

Field provenance identifies the record that owns a value. Relation planners still decide the meaning of membership changes. Removing a tag from a post may delete a pivot. Editing the name may update a shared tag. A derived selection can stay read-only even when its underlying records are otherwise writable.

`adopt()` establishes a baseline without requesting a write. The session records intentions and compares participating representations with their own baselines. Preserve edits made after a replacement, policy checks, transactional guards and reconciliation after confirmation. A failed load or flush must leave existing references and baselines usable for a retry.

## What we learned from Cycle

Cycle's [loader tree](https://github.com/cycle/orm/blob/2.x/src/Select/AbstractLoader.php) composes parser nodes for joined and separately loaded results. Its [M2M loader](https://github.com/cycle/orm/blob/2.x/src/Select/Loader/ManyToManyLoader.php) nests the target under a pivot, and [relation hydration](https://github.com/cycle/orm/blob/2.x/src/Relation/ManyToMany.php) associates targets with pivots. Its [Morph loader](https://github.com/cycle/orm/blob/2.x/src/Select/Loader/Morphed/BelongsToMorphedLoader.php) illustrates deferred binding.

Borrow composition and deferred resolution. In ON Data, definitions already describe links and records already preserve identities. Let the public shape refer to those sources directly. This keeps the intermediate pivot available for identity and writes without introducing a reserved output key or a parallel parser data store.

## Where to resume

Review the extension contracts against further use cases before expanding the API. The [membership tests](../../../tests/ORM/Persistence/RelationFieldTest.php) cover explicit per-field write permission, repeated destinations, paging and retry. The [computed-node tests](../../../tests/Query/Schema/RepresentationSchemaReopenTest.php) cover hidden inputs and reopening. The [Morph tests](../../../tests/Query/MorphToTest.php) measure the query count and exercise scoped four-level reads. The original examples follow.

Start with a small vertical slice of the existing compiler and assembler. Keep existing paths, visibility, aliases and source identities working. The most informative example is **two posts sharing one tag with different pivot positions**, together with a flattened author name.

1. Compile a name-only selection. Verify that hidden keys are available, that the pivot stays internal and that no creator is loaded.
2. Add the position mapping. Verify one shared tag record, two memberships and two independently correct positions. Prove that each field resolves to its intended owner.
3. Exercise an empty list, a filtered page and two aliases of the same relation. Verify independent observations and rollback when a later branch fails.
4. Add a computed leaf outside the core. Use it to test the minimum node contract and hidden dependency discovery.
5. Exercise a four-level path with a dynamic step, repeated IDs and distinct authorization scopes. Measure queries by destination and batch.

The first design question is how a collection node binds its current occurrence to the default field source and any additional sources. Solve that before freezing class names or a public builder. Keep [schema reuse and reopening](./0001-representation-schema-as-reusable-model.md) compatible with this direction.
