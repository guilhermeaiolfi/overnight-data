# Definition API

`ON\Data` separates **mutable schema authoring** (`Definitions` / `CollectionDraft`) from **sealed runtime consumption** (`Registry` / `Collection`), while sharing object-owned child nodes (`Field`, relations, `M2MThrough`, plugins, and widgets) across both phases. This is shared step S1 in [`read-write.md`](./read-write.md).

## Overview

- **Authoring phase:** `Definitions` owns mutable `CollectionDraft` entries and top-level metadata. Providers can fill collections in chunks before `build()`, resume existing drafts, edit after `build()`, and rebuild cleanly.
- **Runtime phase:** `Registry` is a sealed, read-only runtime graph obtained either from cold `$definitions->build()` or warm `Registry::fromArray($cached)`. `Registry` has no public constructor, no `collection()`, and no `all()`.
- **Collection boundary:** `CollectionDraft` intentionally does **not** implement `CollectionInterface` or `DefinitionInterface`, so unbuilt drafts are rejected by queries, `RepresentationSchema`, `Key`, and ORM APIs. Built runtime `Collection` instances implement read-only `CollectionInterface`.
- **Shared nodes & trimmed runtime interfaces:** `Field`, built-in relations, `M2MThrough`, plugins, and UI widgets share one implementation across authoring and runtime. Runtime interfaces (`DefinitionInterface`, `CollectionInterface`, `FieldInterface`, `RelationInterface`, `DisplayInterface`, `InterfaceInterface`) expose getters only.
- **Sealed runtime guards:** Every mutation on a sealed runtime graph (collections, maps, fields, relations, `M2MThrough`, plugins, widgets, `setOptions()`, `extend()`, `through()`, and 2-argument `metadata($key, $value)` even with `null`) throws `SealedDefinitionException`.
- **Non-mutating reads:** Reads never mutate state. `UiDefinitionPlugin::getDisplay()` and `getInterface()` return `null` when unconfigured, and 1-argument `metadata($key)` returns `null` without creating metadata maps.
- **Member access:** Fields, relations, and many-to-many junction metadata are accessed via getters: `getFields()` / `getField()` / `hasField()`, `getRelations()` / `getRelation()` / `hasRelation()`, and `M2MRelation::getThrough()` / `hasThrough()`.
- **`Key`:** Represents simple and composite collection identities over a built `CollectionInterface`.

## Authoring and building

```php
use ON\Data\Definition\Definitions;

$definitions = new Definitions();

// Out-of-order declarations are supported: hasMany can precede the child collection and belongsTo FK.
$definitions->collection('users')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('name', 'string')->end()
    ->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();

$definitions->collection('posts')
    ->primaryKey('id')
    ->field('id', 'int')->end()
    ->field('title', 'string')->end()
    ->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true)->end();

$registry = $definitions->build();

// Built runtime collection has the generated `user_id` FK field; source draft does NOT.
$posts = $registry->getCollection('posts');
$posts->getField('user_id')->getGeneratedFromRelation(); // 'author'
$definitions->getCollection('posts')->hasField('user_id'); // false
```

### Cold build guarantees

- **Isolated working copy:** `Definitions::build()` runs on a detached snapshot of the source graph. Generated fields and build-time mutations exist only on the built `Registry`, never on the source `Definitions`.
- **Failure safety:** If `build()` throws a validation or relation error, the source `Definitions` and any previously built `Registry` instances remain completely untouched. Fix the source and call `build()` again.
- **Reusable source:** You can edit `Definitions` after `build()` and call `build()` again to produce a new, independent sealed `Registry`.
- **Navigation-only `end()`:** Calling `end()` on a collection draft, field, relation, `M2MThrough`, plugin, or UI widget only navigates to the owning node—it never generates fields or validates cross-collection references early.
- **Deterministic polymorphic build steps:** During `build()`, relations implementing `BuildableRelationInterface` run `prepareForBuild()` (to fixed point for chained generated FKs) and then `validateForBuild()`.
  - A single-key `BelongsToRelation` creates its missing local FK field using the referenced field's type and the relation's nullability.
  - An explicitly declared local FK field keeps its custom settings (column, description, etc.); a type mismatch against the target field throws an `InvalidArgumentException` naming both fields and types.
  - Collections without a primary key are allowed; if a primary key or index is declared, every referenced field must exist.
  - Custom relations that do not require join keys (for example computed or virtual relations) are allowed.

## Naming model

Registries restored from exports preserve untouched top-level passthrough sections (such as legacy `views` data) on export. Definition lookups resolve collections.
Field names and relation names share one member namespace within each collection.

- Names must be strings.
- Whitespace-only names are rejected.
- Valid names are preserved exactly as provided.
- Names are runtime context supplied by the owner map key and are not stored redundantly inside canonical child arrays.
- A collection cannot contain both `field('posts')` and `relation('posts', ...)`.

```php
$users->field('posts');
$users->relation('posts', ...); // invalid
```

## Object ownership and plain-data validation

Every definition node stores its state in typed PHP properties (with plain arrays kept where naturally data, such as lists, metadata, and pending lazy slots).

- Nodes do not extend `Dot` or bind to a shared PHP-reference master array.
- Typed value objects such as `StorageType`, `SqlDefault`, and `ForeignKeyAction` stay typed in memory and normalize to plain arrays/scalars on export.
- Plain-data validation runs on assignment for metadata, field defaults/typecasts/generator arguments/validation messages, relation `where`/`orderBy`, plugin values, and widget options: objects, closures, resources, and self-referential array cycles are rejected immediately with `InvalidDefinitionDataException`.
- Caller arrays passed into setters are sanitized by value so external PHP references cannot alias internal definition state.

## Versioned export and lazy warm restoration

`Definitions` and `Registry` use distinct, explicitly versioned plain-data envelopes (no generic unversioned array bags):

- **Authoring source:** `$definitions->toArray()` exports `['kind' => 'definitions', 'version' => 1, 'collections' => [...]]` and restores via `Definitions::fromArray($data)`.
- **Built runtime cache:** `$registry->toArray()` exports `['kind' => 'registry', 'version' => 1, 'collections' => [...]]` and restores via `Registry::fromArray($data)`.
- Passing a `definitions` payload to `Registry::fromArray()`, a `registry` payload to `Definitions::fromArray()`, an unversioned array, or an unsupported version throws `InvalidDefinitionDataException`.

Use trusted arrays produced by `toArray()`. Restore checks the envelope and scans collection entries. It leaves nested data for first access, so loading a cache does not repeat build-time validation. Invalidate built caches when your definitions or generation rules change.

To continue editing later, keep the authoring source separately. For example, a provider can resume a partially defined schema and add more fields before the next build.

```php
$source = $definitions->toArray();
$definitions = Definitions::fromArray($source);
$definitions->collection('posts')->field('summary', 'string');
$nextRegistry = $definitions->build();
```

### Warm cache restore

- `Registry::fromArray($cached)` restores collections, fields, relations, plugins, `M2MThrough`, and UI widgets **lazily** on first access—no field generation and no full rebuild run on warm restore.
- Once hydrated, repeated lookups within the same `Registry` always return the same object instance (`===`), preserving stable node identity (for example for `ScopeSet`).
- `toArray()` always returns a fresh detached plain-data array with no PHP references; mutating the returned array never affects the `Definitions` or `Registry` instance.
- Untouched slots pass straight through on `toArray()` without being hydrated (while still validating plain-data safety).

## Plugins

Typed extras that are not part of the query/ORM kernel live on plugins. On mutable authoring nodes, `extend(PluginClass::class)` creates or resumes the plugin in place on the host (collection draft, field, or relation). At runtime, inspect attached plugins with `hasPlugin($class)` and `getPlugin($class)`.

Pass a second argument to set the plugin `value` and stay on the host. That is the one-value form; omit it to enter the plugin and configure named fields or nested widgets.

```php
$users->extend(SoftDeletePlugin::class, 'deleted_at');

$users->field('status', 'string')
    ->extend(UiDefinitionPlugin::class)
        ->interface(DropdownInterface::class)
            ->placeholder('Select status')
            ->choices(['draft' => 'Draft'])
            ->end()
        ->display(RawDisplay::class)
            ->type('badge')
            ->end()
        ->end()
    ->end();

$registry = $definitions->build();
$ui = $registry->getCollection('users')?->getField('status')?->getPlugin(UiDefinitionPlugin::class);
$ui?->getInterface()?->getChoices();
$ui?->getDisplay()?->getType();

$users->extend(CycleCollectionPlugin::class)
    ->entity(User::class)
    ->repository(UserRepository::class)
    ->mapper(UserMapper::class)
    ->scope(NotDeletedScope::class)
    ->end();
```

Stored under `'extend' => [PluginClass::class => payload]`. Nested `interface()` / `display()` `end()` returns the plugin; plugin `end()` returns the host node. `extend($class, $value)` stores `value` and returns the host.

Widget classes (`DropdownInterface`, `ImageDisplay`, …) are children of `UiDefinitionPlugin`, not of `Field` / `Relation`. Their setters and getters are strictly typed, `setOptions()` / `getOptions()` operate atomically against each widget's typed state, and all widget setters throw `SealedDefinitionException` on a built or restored `Registry`.

`searchable()`, `filterable()`, `sensible()`, `validation()`, `description()`, and `required()` stay on `Field`. Relation `cascade()` and `load()` stay on the relation.

Field `comment()` is removed; use `description()`.

## External schema metadata

Cycle collection class names (`entity`, `repository`, `mapper`, `scope`) live on `CycleCollectionPlugin`. ON\Data Session persistence, query loading, and `CommandExecutor` do not use them.

Relation `cascade()` / `load()` remain on the relation definition. Prefer `exclusive()` for owned-child delete-on-unlink behavior inside ON\Data.
