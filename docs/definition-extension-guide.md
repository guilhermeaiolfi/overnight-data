# Definition Extension Guide

`ON\Data` uses a single-class, object-owned plain-data model. Custom definition classes extend `ON\Data\Definition\DefinitionNode` (or one of the built-in base classes) and store persistent state directly through `set()`, `get()`, and `child()` — with no separate `Mutable*` subclasses, no `exportState()`/`hydrateState()` boilerplate, and no reflection codecs.

## Authoring vs. runtime rules automatically apply

Every `DefinitionNode` resolves its root (`Definitions` or `Registry`) from its owner:

- When owned by `Definitions`, `set()`, `setMany()`, `remove()`, `child()`, and `extend()` succeed.
- When owned by `Registry`, those central choke points automatically throw `SealedDefinitionException` — no subclass needs manual `assertMutable()` guards around ordinary `set()` calls.
- Keep any validation **before** mutating state (or validate inside `setMany()` / before calling external callbacks) so failed calls remain atomic and sealed checks stay ahead of side effects.

## Custom plugins

Prefer a `DefinitionPlugin` subclass for typed extras that should attach cleanly to collections, fields, or relations:

```php
use ON\Data\Definition\Plugin\DefinitionPlugin;

final class SoftDeletePlugin extends DefinitionPlugin
{
    public function column(string $column): static
    {
        return $this->set('column', $column);
    }

    public function getColumn(): ?string
    {
        return $this->getNullableString('column');
    }
}
```

Usage:

```php
// One-value shortcut (stores onto ->value(), returns host):
$users->extend(SoftDeletePlugin::class, 'deleted_at');
$users->getPlugin(SoftDeletePlugin::class)?->getValue();

// Fluent plugin entry (resumes existing plugin on repeat calls):
$users->extend(SoftDeletePlugin::class)
    ->column('deleted_at')
    ->end();
```

`DefinitionPlugin` uses `@template THost of DefinitionNode` so custom plugins can narrow `end()` when dedicated to a specific host type (like `CyclePlugin` returning `Collection`).

## Supported subclass points

You can extend:

- `ON\Data\Definition\Definitions` (custom `defaultCollectionClass()`, `defaultRegistryClass()`, authoring-only `set()`/`get()`/`has()`/`remove()`, `beforeGenerate()`, `afterGenerate()`, and read-only `afterBuild()`)
- `ON\Data\Definition\Registry` (override `fromArray()`/`toArray()` only if custom envelope validation is needed; keep `final protected __construct()`)
- `ON\Data\Definition\Collection\Collection` (override `defaultFieldClass()` to use a custom `Field` subclass by default)
- `ON\Data\Definition\Field\Field`
- `ON\Data\Definition\Relation\AbstractRelation` (or direct `DefinitionNode` implementing `FixedTargetRelationInterface` and optionally `BuildableRelationInterface`)
- `ON\Data\Definition\Display\RawDisplay`
- `ON\Data\Definition\Widget\AbstractWidget`
- Custom nested child nodes extending `DefinitionNode` (accessed via `child()`, `getChild()`, `hasChild()`)

## Storage helpers on `DefinitionNode`

Persistent plain-data configuration belongs in `DefinitionNode::$values`:

- Writes: `set(string $key, mixed $value): static`, `setMany(array $values): static`, `remove(string $key): static`
- Reads: `has(string $key): bool`, `get(string $key, mixed $default = null): mixed`, `getValues(): array`
- Typed readers (throw `InvalidDefinitionDataException` on corrupted stored types): `getString()`, `getNullableString()`, `getBool()`, `getNullableBool()`, `getInt()`, `getNullableInt()`, `getArray()`
- Child slots (stored separately from `$values` under `'children'` and restored lazily): `child()`, `getChild()`, `hasChild()`
- Collection lookups (work in both `Definitions` during `build()` and `Registry` at runtime): `collectionLookup()->getCollection($name)` / `hasCollection($name)`

Never store persistent configuration in raw PHP properties — PHP properties are excluded from `exportDefinition()` and exist strictly for non-serialized runtime caches (which should only be memoized when `$this->isBuilt()` is true).

## Custom relations and build hooks

Call `$this->requireCollectionParent(static::class)` if your relation requires a `Collection` owner. Describe its target, key pairing, cardinality and physical constraints here. Query and ORM choose how to read and write it.

`Definitions::build()` calls two hooks on relations that implement `BuildableRelationInterface`. Both run on a detached working copy. Subclasses of `AbstractRelation` inherit both hooks.

1. `generate(DefinitionBuildContext $context): void` adds missing fields. Generation repeats until the total field count stabilizes, so leave existing fields unchanged. Use `Definitions::beforeGenerate()` or `Definitions::afterGenerate()` for other schema changes. The default implementation adds nothing.
2. `validate(DefinitionBuildContext $context): void` checks the result after `afterGenerate()`. Call `parent::validate($context)` to keep the checks for a declared target, matching key counts and existing fields. Relations that pair keys through a junction can validate each side independently, as `M2MRelation` does.

## Relation loaders and planners

Register custom behavior before `build()`. This example assumes an application-defined `MorphRelation` and existing key fields. All relations of this exact type use the registered handlers except where a relation overrides them.

```php
$definitions
    ->metadata('query.loaders.' . MorphRelation::class, MorphLoader::class)
    ->metadata('orm.planners.' . MorphRelation::class, MorphPlanner::class);

$definitions->collection('posts')->relation('pinnedComments', MorphRelation::class)
    ->collection('comments')->innerKey('id')->outerKey('parent_id')
    ->metadata('query.loader', PinnedCommentsLoader::class)
    ->metadata('orm.planner', null);
```

Query and ORM resolve each key independently. Local metadata wins, followed by registry metadata for the **exact** relation class, then the consumer's built-in handler. Subclasses have to opt in. A missing handler leaves that operation unavailable. An explicit `null` at either level stops the search. Here, `pinnedComments` can be loaded but cannot be edited through a relation planner. Its physical foreign keys stay unchanged.

Only class names and plain values enter the cache. Each consumer checks its interface when resolving the handler. See the [session contracts](orm/session.md#relation-handlers) for the differences between SQL loading, in-memory navigation and write planning.

## Required invariants

- Inherit `DefinitionNode::__construct(...)` rather than declaring an incompatible public constructor; `DefinitionFactory` instantiates and restores nodes via `createNew()` and `fromState()`.
- Keep exported state as plain data only: scalars (`string`, `int`, `float`, `bool`), `null`, and non-cyclic arrays of plain data. Objects, closures, and resources are rejected on assignment and export.
- Implementing only `FieldInterface` or `RelationInterface` without extending `DefinitionNode` is unsupported for registry export/restoration.
- Do not create orphan stored nodes or clone `DefinitionNode` instances (`__clone()` throws `LogicException`).

## Generated collections

A relation implementing `CollectionContributorInterface` can call `$context->ensureCollection($name)` after behavior declarations and before field generation. The build works on a detached graph. It returns an existing explicit collection unchanged or creates an internal collection with `isGenerated()` set to true. Generated collections are excluded from the public registry catalog and global behavior defaults. Internal consumers use `resolveCollection()` or `allCollections()`, including schema generation. This distinction controls discovery and does not grant permissions.

M2M uses the union of both through key lists for a generated primary key, retaining shared components once. It binds each endpoint by collection and ordered field pairs, reusing matching unfiltered BelongsTo declarations. If a name collides with a field or another endpoint, a numeric suffix disambiguates it. The binding survives cache restoration. Explicit pivots retain their primary key, extra fields and column mappings. No inverse is added to the owner or target.

## Relation result origins

Call `resolveMember($name)` on a collection or relation definition. Both return a `ResolvedMember` for a known name or `null` for an unknown name. A relation can also return a `DeferredMember` when a row must identify the destination. The resolved result holds the field or relation definition in `member` and the ordered links from the item to its declaring record in `via`. Direct members have an empty `via`. Only Query creates `FieldRef`, `RelationRef` and `DeferredRef`.

`RelationDefinition` uses `ResolvesRelationMembers`. Each built definition shares one validated `getRelationPath()` across queries, schemas and loaders. Member lookup delegates to the next relation or the destination collection. A missing member on a known destination stays unknown. Each deferred path is resolved against the selected destination with its own read policy.

A direct relation presents its structural target. A relation implementing `RelationResultSourceInterface` supplies the next declaration via `getResultRelation()`. Use `hasResultFilter()` to flag intermediate restrictions that indexes cannot reproduce. `RelationPath` follows those declarations until it reaches a direct result. It preserves each step even when the same collection appears several times and rejects cycles of declarations. Call `resolveStep($index, $sourceValues)` with the step's own source row for a dynamic target.

`membershipCollections()` lists each intermediate collection and the fixed destination once. Scopes, read policies and replacement checks use this list. The read operation checks a dynamic destination when its source row identifies it.

For `orders.products`, the first link reaches `order_items`. The product link can be a declared relation or a private endpoint. `resolveMember('quantity')` on the products relation returns an exposed item field with an empty `via`. `resolveMember('manufacturer')` returns the product's manufacturer relation with the product link in `via`. The compiler appends that manufacturer relation when entering the next item. A flat `manufacturer.name` reaches the same record. The specialized loader uses this path for its SQL joins, while in-memory navigation follows the same links through the record index. Each structural step runs its own loader. The loader that owns the statement can map several steps before execution. The relation planner decides how to add or remove links.

## Structural links

For a relation exposing an intermediate field, override `resolveMember($name)` and delegate ordinary names to the parent. Reject ambiguous names. Return `ResolvedMember::expose($this, $field)` for a declared intermediate field. Supply `writable: true` only for editable fields.

A selected relation has one `Load` per resolved link. The public `$load->getSelection()` stays the same across the chain. Only the first loader receives `getSelectionOptions()`. It applies the requested strategy, filtering and ordering once. Subsequent loaders receive `null`. `$load->getRelation()`, `getCollection()` and `getKeys()` describe the current step. `$load->getNext()` leads to the next step and `$load->getResult()` leads to the represented destination. Each step has its own owner records (`getOwners()`), key references (`getReferences()`), input and set of matching records.

For `orders.products`, map the private item level to the join that reads `order_items` and the result level to the product query. The two levels read the same SQL rows. The product loader can see its existing mapping, and a separate prices loader receives distinct products. A queryless item loader may instead supply logical item fields and let the product loader prepare a separate statement.

```php
// Inside the order item loader, $query selects products and joins order_items.
$load->bindSource($itemsJoin);             // quantity and slot from order_items
$load->getResult()->bindSource($query);    // name and identity from products
```

Use `AbstractLoader::load()` for ordinary mapped rows. Supply only authorized data. Unmatched rows stay local to the loader branch, even when the session already knows the same key. Use `Session::load()` for explicit preloading. `$record->getFields()` includes earlier fragments in this branch. A custom loop can call `$load->putRow($row)` to retain the planned expressions, or `$load->put($fields)` for logical data. Supply `owner: $item` to bind a specific parent. `Load` checks the oriented keys and the level that produced the handle. It rejects a second target for a singular link. Repeated copies of a keyed item collapse while different slots remain distinct. Unkeyed links retain one appearance per destination. See [custom ordered items](../tests/ORM/Query/OccurrenceLoaderTest.php) and the [loader lifecycle](query/relation-loading.md#custom-loaders).

Implement `RelationSchemaResolverInterface` on a relation that describes a directed link. On a `DefinitionNode` using `ResolvesRelationSchema`, implement `createSchema(array $sourceValues)` and return a `RelationSchema` with the source and target collections, logical field pairing, structural cardinality and `ReferenceSide`. The reference side carries the referencing fields even when DDL is disabled.

Declare every logical field that determines the link in `getResolverFields()`. The default `[]` means `resolveSchema()` needs no row. Only built definitions cache a fixed schema. `RelationPath::fixedStep($index)` returns the validated link when available, or null for a row-dependent or nonstructural step.

Validate all known targets in `validate()` using `$link->keys->assertCompatible($link->source, $link->target, $this->getName())`. The built-in relations already do this for their declared keys. If only a source row can identify the destination, your resolver must choose fields with compatible canonical storage scalars. For example, an integer reference can select targets with integer keys, including the `integer` alias. The runtime trusts the returned link.

For a row-dependent destination, extend `RelationDefinition`. It checks that the resolver fields and inner keys exist on the source without looking up a target. Correlation always requests the inner keys. Include a key in `getResolverFields()` as well if its value determines the link. For example, a resolver returning `['kind', 'lookup']` can use `kind` to choose a collection and `lookup` to choose its primary or alternate key. The trait passes only those declared values to `createSchema()` and rejects absent or null inputs on direct calls. During a fetch, [MorphToLoader](query/relation-loading.md#morphto) handles null references before resolution.

`AbstractRelation` adds the `FixedTargetRelationInterface` contract with a collection, outer fields and a fixed key pairing. Use `RelationTarget::requireFixed($relation)` only in operations that inherently require these endpoint declarations. Schema tools and tenant validation have no source row.

For `FirstOfMany`, the schema reports MANY and `getCardinality()` reports SINGLE. This derived relation contributes no foreign key. For M2M, `$relation->resolveSchema()` links the owner to the pivot and `$relation->getThrough()->resolveSchema()` links the pivot to the final target. Each link describes one pair of collections. Filters, ordering, loaders and planners stay on the declaration or its metadata.
