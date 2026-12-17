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
- **Runtime readiness checks:** Query, Schema, Mapper, ORM, and SQL runtime entry points (`SelectQuery`, `Join`, `ScopeSet`, `Key`, `RepresentationSchema`, `Session`, `RecordState`, `SqlCommandCompiler`, `GenerationContext`, `MappingOptions`, etc.) verify `$collection->assertBuilt()` (via `RuntimeDefinition::assertBuilt()`) and throw `UnbuiltDefinitionException` if given an unbuilt collection from `Definitions`.
- **Reusable authoring snapshots:** `Definitions` stays mutable and reusable after `build()`. Failed builds leave source `Definitions` untouched.

## Overview

- `Definitions` is the mutable authoring root; `Registry` is the sealed runtime root. Both implement `CollectionLookupInterface`.
- `Collection` owns `FieldMap` (`getFields()` / `getField()` / `hasField()`), `RelationMap` (`getRelations()` / `getRelation()` / `hasRelation()`), primary key, indexes, and collection metadata.
- Fluent navigation uses `->end()`: `Collection::end()` returns `Definitions`, `Field::end()` and `AbstractRelation::end()` return `Collection`, `M2MThrough::end()` returns `M2MRelation`, `DefinitionPlugin::end()` returns its host node, and UI widgets (`RawDisplay::end()`, `AbstractWidget::end()`) return `UiPlugin`.
- Built-in collection relation shortcuts: `hasMany()`, `hasOne()`, `belongsTo()`, and `manyToMany()` (alongside generic `relation($name, $class)`).
- Reopening an existing collection (`collection($name)`), field (`field($name)`), or relation (`relation($name)`) without a class resumes the stored custom subclass. Passing a mismatched class or changing an existing field's type via `field($name, $newType)` throws; use `type()` to change a field's type explicitly.
- `Key` represents simple and composite collection identities on built collections.

## Build pipeline, policies, and behaviors

`Definitions` and `Collection` provide fluent authoring declarations for policies and behaviors:

- `$collection->policy(MyPolicy::class)` declares the collection's authorization policy (`ON\Data\Policy\CollectionPolicyInterface`).
- `$collection->use(MyBehavior::class, $options)` attaches or overrides a collection behavior (`ON\Data\Behavior\Behavior`), and `$collection->without(MyBehavior::class)` excludes it (including matching global rules).
- `$definitions->use(MyRegistryBehavior::class, $options)` registers a registry-wide behavior (`ON\Data\Behavior\RegistryBehavior`), and `$definitions->without(MyRegistryBehavior::class)` removes it.
- `$definitions->use(MyBehavior::class, $options, only: [...], except: [...])` applies a global collection behavior to matching non-hidden, non-`autoGeneratedPivot` collections (hidden/pivot collections can still opt in via local `Collection::use()`).

Pending declarations are stored as plain authoring data so they survive `Definitions::toArray()` / `Definitions::fromArray()` round-trips without entering the sealed `Registry`.

`Definitions::build(?ServiceResolverInterface $services = null)` clones a detached working copy of the authoring graph (defaulting to `SimpleServiceResolver` when `$services` is omitted) and runs:

1. `beforeGenerate(DefinitionBuildContext $context)` — subclass extension hook.
2. Policy and behavior compilation (`beforeGenerate` phase) — runs `RegistryBehavior::define(Definitions, array)` to a fixpoint, compiles policies (`data.policy`), global/local behavior overrides (`data.behaviors`), and registry behaviors (`data.registryBehaviors`) via `DefinitionMetadata`, clears authoring-only pending bookkeeping, and runs `Behavior::define(Collection, array)` across all collections including dynamically created ones.
3. `BuildableRelationInterface::generate(DefinitionBuildContext $context)` — runs idempotent, additive field generation until total field count stabilizes (for example, `BelongsToRelation` creates missing single-key local FK fields using the target field's type, `unsigned`, `maxLength`, `dataType`, and relation nullability). Because FK generation runs during `build()`, `->end()` is pure navigation and collections can be declared in any order.
4. `afterGenerate(DefinitionBuildContext $context)` — subclass extension hook running after relation field generation.
5. Behavior validation and registry post-define (`afterGenerate` phase) — runs `Behavior::validate(Collection, array)` (after relation-generated fields are present) and `RegistryBehavior::afterDefine(Definitions, array)`.
6. Structural validation — verifies every primary key and index references existing fields, hydrates stored field definitions and verifies every field declares a type, and runs `BuildableRelationInterface::validate($context)` (checking targets, keys, FK types, and both M2M legs independently).
7. `Registry::fromArray($payload)` — emits the sealed runtime `Registry`, followed by the read-only `afterBuild(Registry $registry)` hook.

Warm-restored registries (`Registry::fromArray($cached)`) never replay build hooks. Use `DataRuntimeProvider` (wrapping a `DataRuntime` or lazy closure) so offline definition builds never open database connections.

At runtime, `OperationContext` + `Action`, `PolicyResolver` + `PolicyGate` (deny-by-default, transport-neutral `AccessDeniedException` with `isGuest()`), and `BehaviorResolver` (with stable per-operation handler instances even for transient factories, plus runtime-only registrations via `registerForCollection()` / `registerForRegistry()` without mutating the sealed `Registry`) consume the compiled metadata.

## Naming model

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

- `Definitions::toArray()` / `Definitions::fromArray(array $data)` use envelope `'kind' => 'definitions'`, `'version' => 1`.
- `Registry::toArray()` / `Registry::fromArray(array $data)` use envelope `'kind' => 'registry'`, `'version' => 1`.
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
