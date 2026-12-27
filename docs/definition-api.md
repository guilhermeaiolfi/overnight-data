# Definition API

`ON\Data` separates **mutable schema authoring** (`Definitions`) from **sealed runtime consumption** (`Registry`). Every definition node (`Collection`, `Field`, relations, plugins, displays, and widgets) is a single class extending `ON\Data\Support\DefinitionNode` that owns its own sparse plain-data state (no shared `Dot` array or live PHP references). This is shared step S1 in [`read-write.md`](./read-write.md).

## Authoring vs. runtime lifecycle

```php
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Plugin\UiPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Widget\Dropdown;

$definitions = new Definitions();

$definitions->collection('users')
    ->table('users')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('status', 'string')
        ->default('active')
        ->extend(UiPlugin::class)
            ->widget(Dropdown::class)
                ->choices(['active' => 'Active', 'inactive' => 'Inactive'])
                ->end()
            ->display(RawDisplay::class)
                ->type('badge')
                ->end()
            ->end()
        ->end()
    ->hasMany('posts', 'posts')
        ->innerKey('id')
        ->outerKey('user_id')
        ->end();

$definitions->collection('posts')
    ->primaryKey('id')
    ->field('id', 'int')->autoIncrement(true)->end()
    ->field('title', 'string')->end()
    ->belongsTo('author', 'users')
        ->innerKey('user_id')
        ->outerKey('id')
        ->end();

// Cold build produces an independent, validated, sealed runtime Registry:
$registry = $definitions->build();

// Production cache round-trip:
$cached = $registry->toArray();
$warmRegistry = Registry::fromArray($cached);
```

- **Ownership is sealing:** Nodes owned by `Definitions` are mutable for authoring (`$definitions->collection('users')`, `->field(...)`, `->hasMany(...)`, etc. return concrete classes with fluent setters). Nodes owned by `Registry` are sealed (`$registry->getCollection('users')`, `->getField(...)`, `->getRelation(...)`, etc. return read-only contracts).
- **Read-only runtime contracts:** `CollectionInterface`, `FieldInterface`, `RelationInterface`, `FieldMapInterface`, `RelationMapInterface`, `DisplayInterface`, and `WidgetInterface` expose read-only getters only. Even if a caller narrows a built node back to its concrete class, centralized mutation choke points (`DefinitionNode::set()`, `child()`, `extend()`, `FieldMap::createOrReturn()`, and `RelationMap::createOrReturn()`) reject post-build edits with `SealedDefinitionException`.
- **Runtime readiness checks:** Query, Schema, Mapper, ORM, and SQL runtime entry points (`SelectQuery`, `Join`, `ScopeSet`, `Key`, `RepresentationSchema`, `Session`, `GenerationContext`, `MappingOptions`, etc.) verify `$collection->assertBuilt()` and throw `UnbuiltDefinitionException` if given an unbuilt collection from `Definitions`.
- **Reusable authoring snapshots:** `Definitions` stays mutable and reusable after `build()`. Failed builds leave source `Definitions` untouched.

## Overview

- `Definitions` is the mutable authoring root; `Registry` is the sealed runtime root. Both implement `CollectionLookupInterface`.
- `Collection` owns `FieldMap` (`getFields()` / `getField()` / `hasField()`), `RelationMap` (`getRelations()` / `getRelation()` / `hasRelation()`), primary key, indexes, and collection metadata.
- Fluent navigation uses `->end()`: `Collection::end()` returns `Definitions`, `Field::end()` and `AbstractRelation::end()` return `Collection`, `M2MThrough::end()` returns `M2MRelation`, `DefinitionPlugin::end()` returns its host node, and UI widgets (`RawDisplay::end()`, `AbstractWidget::end()`) return `UiPlugin`.
- Built-in collection relation shortcuts: `hasMany()`, `hasOne()`, `belongsTo()`, and `manyToMany()` (alongside generic `relation($name, $class)`).
- Reopening an existing collection (`collection($name)`), field (`field($name)`), or relation (`relation($name)`) without a class resumes the stored custom subclass. Passing a mismatched class or changing an existing field's type via `field($name, $newType)` throws; use `type()` to change a field's type explicitly.
- `Key` represents simple and composite collection identities on built collections.

## Build pipeline, policies, and behaviors

Declare a policy per collection. Apply a behavior to a single collection or register a global rule with optional `only` and `except` lists.

```php
$definitions = new Definitions();
$definitions->use(TrackChanges::class, except: ['imports']);
$definitions->collection('posts')
    ->policy(PostPolicy::class)
    ->use(TrackChanges::class, ['field' => 'edited_at']);
$definitions->collection('drafts')->without(TrackChanges::class);

$registry = $definitions->build();
```

In this example, `TrackChanges` extends `Behavior` and `PostPolicy` implements `CollectionPolicyInterface`. Local options replace the global options without moving the behavior in the execution order. Global rules skip hidden collections and generated collections. Either can opt in locally. Use `Definitions::use()` and `Definitions::without()` with a `RegistryBehavior` to add or remove a registry-wide hook.

Source snapshots preserve the declarations. Each `build()` works on a detached copy and runs these steps in order.

1. `Definitions::beforeGenerate()` lets a subclass add declarations.
2. Registry behaviors run `define()` before collection behaviors. A registry hook can register another registry hook or global rule. Collection hooks may create collections and attach additional handlers. Each handler defines a given collection once. Changing its options after that point raises `LogicException`.
3. `BuildableRelationInterface::generate(DefinitionBuildContext $context)` — runs idempotent, additive field generation until total field count stabilizes (for example, `BelongsToRelation` creates missing single-key local FK fields using the target field's type, `unsigned`, `maxLength`, `dataType`, and relation nullability). Because FK generation runs during `build()`, `->end()` is pure navigation and collections can be declared in any order.
4. `afterGenerate(DefinitionBuildContext $context)` — subclass extension hook running after relation field generation.
5. Behavior validation and registry post-define (`afterGenerate` phase) — runs `Behavior::validate(Collection, array)` (after relation-generated fields are present) and `RegistryBehavior::afterDefine(Definitions, array)`.
6. Structural validation — verifies every primary key and index references existing fields, hydrates stored field definitions and verifies every field declares a type, and runs `BuildableRelationInterface::validate($context)` (checking targets, keys, FK types, and both M2M legs independently).
7. `Registry::fromArray($payload)` — emits the sealed runtime `Registry`, followed by the read-only `afterBuild(Registry $registry)` hook.

The sealed registry stores plain metadata under `data.policy`, `data.behaviors` and `data.registryBehaviors`. Use the DSL to declare these entries. Restoring a cache with `Registry::fromArray()` skips all build hooks.

### Services and operation lifetimes

`build()` defaults to `SimpleServiceResolver`, which can instantiate classes with no required constructor parameters. For injected dependencies, supply the same bindings at build time and at runtime. `instance()` shares a service. `factory()` supplies a fresh instance on each resolution. Use `DataRuntimeProvider` with a closure to defer database setup until the first call to `get()`.

```php
$services = (new SimpleServiceResolver())->factory(
    TrackChanges::class,
    static fn () => new TrackChanges(),
);
$registry = $definitions->build($services);
$policies = new PolicyGate(new PolicyResolver($services));
$behaviors = new BehaviorResolver($services);
$context = new OperationContext($registry->getCollection('posts'), Action::Get, $user);
$policies->authorize($context);
$result = $behaviors->run($context, $readPost);
```

`PolicyGate` denies access by default. A denial throws `ON\Data\Policy\Exception\AccessDeniedException`. Its `isGuest()` method lets the calling application choose an appropriate response.

Pass the same `OperationContext` to `forCollection($collection, $context)` and `forRegistry($registry, $context)` throughout the operation, including commit or rollback. This reuses the handlers selected by `run()` even with transient factories. Lookups without a context resolve independently. Runtime-only `registerForCollection()` and `registerForRegistry()` registrations belong to the resolver and leave the cached registry unchanged.

## Naming model

When two logical fields share a column, `CollectionInterface::fieldAliases()` provides the definition-owned `FieldAliases` view of their logical equivalence groups, canonical representatives (preferring a primary key field when present, otherwise declaration order), alias-closed field lists, and canonical PHP value expansion with conflict checks. Logical-to-physical column translation remains separate (`FieldInterface::getColumn()`, `getFieldNameByColumn()`, `mapRowFromColumns()`).

`getKeyFromRecord()` accepts any declared logical alias of a primary key field. If `id` and `legacyId` share the column `item_id`, a record containing only `legacyId` yields a key named `id`. Supplying different values for the two aliases raises `InvalidPrimaryKeyException`. The physical column name alone cannot supply the key. For an explicit associative key passed to `getKey()`, use the declared primary key names.

Field permissions apply to every logical alias of a shared value. For example, if `title` and `internalTitle` share a value, a policy granting only `title` cannot expose it. Wildcard reads omit both names, and an explicit selection is denied. Writes also require permission for both names.

Field names and relation names share one member namespace within each collection (`DefinitionNameConflictException` on collision).

- Names must be non-empty, non-whitespace strings and are preserved verbatim.
- Names are supplied by the owner map key rather than stored redundantly inside child arrays.
- A collection cannot declare both `field('posts')` and `relation('posts', ...)`.

## Metadata

`Definitions`, `Collection`, `Field`, and relations share the same dot-path metadata API:

- `getMetadata(string $key, mixed $default = null): mixed` (literal keys take precedence over dot-separated nested paths)
- `hasMetadata(string $key): bool`
- `metadata(string $key, mixed $value): static` (explicit `null` values are stored and remain distinct from absent keys)
- `removeMetadata(string $key): static`

Authoring-only state on `Definitions` subclasses can also use `set()`, `get()`, `has()`, and `remove()` so it survives `Definitions::toArray()`/`fromArray()` and working clones without entering the compiled `Registry`.

## Export, caching, and warm restoration

Each node exports sparse plain-data arrays (`class`, plus non-empty `values`, `children`, `plugins`, and `fields`/`relations` on `Collection`) with zero PHP references:

- `Definitions::toArray()` / `Definitions::fromArray(array $data)` use envelope `'kind' => 'definitions'`, `'version' => 2`.
- `Registry::toArray()` / `Registry::fromArray(array $data)` use envelope `'kind' => 'registry'`, `'version' => 3`.
- Rebuild version 1 caches from source after migrating [relation overrides](definition-extension-guide.md#relation-loaders-and-planners). Both readers reject the old format to prevent silently losing custom behavior.
- Plain-data validation (`PlainData::sanitize()`) runs at assignment (`set()`, `metadata()`, `extend($class, $value)`) and on export, rejecting closures, objects, resources, and cyclic array references while detaching any PHP references.
- `Registry::fromArray()` keeps collection, member, child, and plugin slots as raw arrays until first accessed (O(1) warm startup), restoring each wrapper lazily once with stable object identity (`===`) per registry instance.
- Unknown top-level keys (such as legacy `views`) pass through round-trips untouched. Legacy unversioned caches must be regenerated from `Definitions::build()`.

## Plugins and UI widgets

Typed extras live on `DefinitionPlugin` subclasses via `extend()` / `getPlugin()` (`UiPlugin` for `widget()` + `display()`, `CyclePlugin` for Cycle ORM bridges, or custom plugins):

- `extend(PluginClass::class)` creates or resumes the plugin and returns it; `end()` returns the host node.
- `extend(PluginClass::class, $value)` validates `$value`, stores it on the plugin, and returns the host node.
- On `UiPlugin`, `getDisplay()` returns the configured display or memoizes a default `RawDisplay` without mutating stored state or exported arrays.
- Bulk widget updates via `setOptions(array $options)` validate every option name and type atomically against `optionSchema()`, accept `null` on nullable options, and `getOptions()` preserves `false`, `0`, `0.0`, `''`, and `[]` while omitting `null`.

## External schema metadata

- Cycle collection class names (`entity`, `repository`, `mapper`, `scope`) live on `CyclePlugin`. `ON\Data` Session persistence, query loading, and `CommandExecutor` do not interpret them.
- Relation `cascade()` and `load()` remain on relation definitions for external schema tools; prefer `exclusive()` for owned-child delete-on-unlink behavior inside `ON\Data`.
- Field `comment()` was removed; use `description()`.
