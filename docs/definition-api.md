# Definition API

`ON\Data` separates **mutable schema authoring** (`Definitions`) from **sealed runtime consumption** (`Registry`). Every definition node (`Collection`, `Field`, relations, plugins, displays, and widgets) is a single class extending `ON\Data\Definition\DefinitionNode` that owns its own sparse plain-data state (no shared `Dot` array or live PHP references).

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

In this example, `TrackChanges` extends `Behavior` and `PostPolicy` implements `CollectionPolicyInterface`. Local options replace the global options without moving the behavior in the execution order. Global rules skip hidden collections and generated collections. Either can opt in locally. Use `Definitions::use()` without filters for a definition-level registration. `Definitions::without()` removes it.

Source snapshots preserve the declarations. Each `build()` works on a detached copy and runs these steps in order.

1. `Definitions::beforeGenerate()` lets a subclass add declarations.
2. Registry behaviors run `define()` before collection behaviors. A registry hook can register another registry hook or global rule. Collection hooks may create collections and attach additional handlers. Each handler defines a given collection once. Changing its options after that point raises `LogicException`.
3. `BuildableRelationInterface::generate(DefinitionBuildContext $context)` — runs idempotent, additive field generation until total field count stabilizes (for example, `BelongsToRelation` creates missing single-key local FK fields using the target field's type, `unsigned`, `maxLength`, `dataType`, and relation nullability). Because FK generation runs during `build()`, `->end()` is pure navigation and collections can be declared in any order.
4. `afterGenerate(DefinitionBuildContext $context)` — subclass extension hook running after relation field generation.
5. Static `validate()` runs after relation fields have been generated. Collection registrations run first, followed by definition-level registrations.
6. Structural validation — verifies every primary key and index references existing fields, hydrates stored field definitions and verifies every field declares a type, and runs `BuildableRelationInterface::validate($context)` (checking targets, keys, FK types, and both M2M legs independently).
7. `Registry::fromArray($payload)` — emits the sealed runtime `Registry`, followed by the read-only `afterBuild(Registry $registry)` hook.

The sealed registry stores plain metadata under `data.policy`, `data.behaviors` and `data.registryBehaviors`. Use the DSL to declare these entries. Restoring a cache with `Registry::fromArray()` skips all build hooks.

### Relation key types

Declare the same field type on both sides of each relation key. If `users.id` is `int`, declare `posts.authorId` as `int` too. The build compares type names exactly, so even `integer` fails in this example. The same rule applies to custom types and relations with foreign keys disabled.

`build()` checks every key component, each side of a pivot independently, and every declared morph target. Built and restored registries trust that validation. A [custom relation](definition-extension-guide.md) that chooses a target unavailable during the build must guarantee compatible keys for that target.

### Services and operation lifetimes

The compiler calls `Behavior::define(Definitions $definitions, ?Collection $collection, array $options)` and `Behavior::validate()` with the same arguments. Options must be plain data. A collection registration receives that collection. An unfiltered `$definitions->use()` receives `null`. The behavior decides what to do with the whole graph. It can create shared collections, attach other behaviors or subscribe to collection creation.

```php
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\Timestamps;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\CollectionHook;
use ON\Data\Definition\Definitions;

final class TrackPublished extends Behavior
{
    public static function define(Definitions $definitions, ?Collection $collection, array $options): void
    {
        if ($collection !== null) {
            $collection->use(Timestamps::class);
            return;
        }

        $definitions->on(CollectionHook::Define, static function (Collection $target): void {
            if ($target->hasField('published')) {
                $target->use(Timestamps::class);
            }
        });
    }
}
```

Register `CollectionHook::Define` before the collection phase. It runs once per collection, including collections added later by other behaviors and relation contributors. Local declarations and exclusions take precedence. The callback lives only in memory. To preserve it across a source snapshot, register it inside a behavior's `define()` as above. Registry restoration skips the entire build.

Definition-level behavior subscriptions stay active on the registry. A behavior that expands itself into collection defaults calls `$definitions->without(self::class)` during `define()` before subscribing to `CollectionHook::Define`. The [built-in behaviors](../src/Behavior/AppliesToCollections.php) use this pattern. Keeping the same class registered on both the registry and a collection is an error.

Direct collection declarations and exclusions take precedence over filtered `only` or `except` rules. Filtered rules take precedence over defaults supplied through `CollectionHook::Define`, regardless of declaration order. Among matching filtered rules for a class, the last rule supplies its options. `Definitions::without()` removes the registry declaration and leaves filtered rules intact.

At runtime, inject dependencies through the behavior constructor. Pass a `Psr\Container\ContainerInterface` to the runtime or use the standalone `ON\Data\Support\SimpleContainer`. Its `instance()` method shares an object and `factory()` creates a fresh object on each lookup. To defer database setup until a handler calls `get()`, supply a closure to `DataRuntimeProvider`.

```php
$container = (new SimpleContainer())->factory(
    TrackChanges::class,
    static fn () => new TrackChanges(),
);
$registry = $definitions->build();
$policies = new PolicyGate(new PolicyResolver($container));
$behaviors = new BehaviorResolver($container);
$context = new OperationContext($registry->getCollection('posts'), Action::Get, $user);
$policies->authorize($context);
$result = $behaviors->run($context, $readPost);
```

`PolicyGate` denies access by default. A denial throws `ON\Data\Policy\Exception\AccessDeniedException`. Its `isGuest()` method lets the calling application choose an appropriate response.

The container controls reuse. Store per-operation values in hook metadata. Pass an immutable [behavior set](behaviors.md#composing-behaviors) to `new BehaviorResolver($container, behaviors: $set)` for runtime-only registrations. These leave the cached registry unchanged.

## Naming model

Each physical column belongs to one field per collection. Both `Definitions::build()` and `Registry::fromArray()` reject duplicate mappings. Use the declared field name for records, keys, indexes, policies and direct collection writes. For example, `field('firstName', 'string')->column('first_name')` defines a single field named `firstName`.

To expose another name, [alias the field in the projection](orm/session.md#writing-through-a-field-alias). Reading and writing `givenName` through that projection uses the permissions and conversion of `firstName`.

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
- `Registry::toArray()` / `Registry::fromArray(array $data)` use envelope `'kind' => 'registry'`, `'version' => 5`. Rebuild older caches from definitions so relation keys pass the current build checks. Restore only unmodified registry exports.
- Plain-data validation (`PlainData::sanitize()`) runs at assignment (`set()`, `metadata()`, `extend($class, $value)`) and on export, rejecting closures, objects, resources, and cyclic array references while detaching any PHP references.
- `Registry::fromArray()` checks column mappings on restore. Standard definitions stay lazy. Custom definitions can be loaded during validation. Each restored object has stable identity within its registry.
- Unknown top-level keys pass through round-trips untouched.

Use `$registry->getReferencingForeignKeys('authors')` to find the constraints that reference `authors`, including those declared only on another collection. Each `ForeignKeySpec` uses logical field names. Inverse declarations describe one constraint. Setting `foreignKey(false)` on either side suppresses it. Schema generation and ORM readback use the same index, which can be read without loading the related collections.

## Plugins and UI widgets

Typed extras live on `DefinitionPlugin` subclasses via `extend()` / `getPlugin()` (`UiPlugin` for `widget()` + `display()`, `CyclePlugin` for Cycle ORM bridges, or custom plugins):

- `extend(PluginClass::class)` creates or resumes the plugin and returns it; `end()` returns the host node.
- `extend(PluginClass::class, $value)` validates `$value`, stores it on the plugin, and returns the host node.
- On `UiPlugin`, `getDisplay()` returns the configured display or memoizes a default `RawDisplay` without mutating stored state or exported arrays.
- Bulk widget updates via `setOptions(array $options)` validate every option name and type atomically against `optionSchema()`, accept `null` on nullable options, and `getOptions()` preserves `false`, `0`, `0.0`, `''`, and `[]` while omitting `null`.

## External schema metadata

- Cycle collection class names (`entity`, `repository`, `mapper`, `scope`) live on `CyclePlugin`. `ON\Data` Session persistence, query loading, and `CommandExecutor` do not interpret them.
- Relation `cascade()` and `load()` remain on relation definitions for external schema tools; prefer `exclusive()` for owned-child delete-on-unlink behavior inside `ON\Data`.
