# Definition API

`ON\Data` represents schema definitions as object-owned nodes with typed properties that export to and restore from plain-data arrays. This is shared step S1 in [`read-write.md`](./read-write.md).

## Overview

- `Registry` owns the collection definitions and registry-level metadata.
- A `Collection` owns typed collection properties, its `FieldMap`, its `RelationMap`, indexes, and metadata.
- Child nodes (`Field`, relations, `M2MThrough`, plugins, display widgets, and interface widgets) own their own typed properties directly—there is no shared reference-bound master array.
- Plugins attach extra typed data through `extend()` / `getPlugin()` (UI widgets, Cycle collection bridges, and custom plugin classes).
- Definitions are created through owner APIs such as `Registry::collection()`, `DefinitionInterface::field()`, and `DefinitionInterface::relation()`.
- Fields, relations, and many-to-many junction metadata are accessed via getters: `getFields()` / `getField()` / `hasField()`, `getRelations()` / `getRelation()` / `hasRelation()`, and `M2MRelation::getThrough()` / `hasThrough()`.
- `Key` represents simple and composite collection identities.

## Naming model

Registries restored from older exports preserve untouched top-level sections (such as raw `views` data) on export. Definition lookups resolve collections.
Field names and relation names share one member namespace within each collection.

- Names must be strings.
- Whitespace-only names are rejected.
- Valid names are preserved exactly as provided.
- Names are runtime context supplied by the owner map key and are not stored redundantly inside canonical child arrays.
- A definition cannot contain both `field('posts')` and `relation('posts', ...)`.
- This keeps future member access unambiguous, for example `$users->name` and `$users->posts`.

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

## Export and restoration

`Registry::all()` exports a fresh canonical plain-data array with no PHP references.

- Mutating the exported array—or mutating a restored `Registry`—never affects the original registry or its nodes.
- Untouched collections, fields, relations, plugins, `M2MThrough` slots, UI widgets, and unmanaged top-level sections (such as `views`) pass straight through on export without being hydrated.
- Export validates untouched slots so corrupted raw data cannot leak objects, resources, closures, or reference cycles.
- `new Registry($registry->all())` restores the same canonical structure lazily.
- Restored arrays must already be canonical and include any required class discriminators for custom stored nodes.
- Once hydrated, repeated lookups within the same owner always return the same object instance, preserving stable node identity (for example for `ScopeSet`).

## Compatibility note

Legacy caches that depended on registry-side normalization or field-level `pk` migration are no longer supported. Regenerate those caches from current fluent definitions before restoring them.

## Plugins

Typed extras that are not part of query/ORM kernel live on plugins. `extend(PluginClass::class)` creates the plugin in place on the host (collection, field, or relation), the same way `display()` / `interface()` create widgets. A second `extend()` for the same class resumes that plugin. Restore with `getPlugin($class)`.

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

$ui = $users->getField('status')?->getPlugin(UiDefinitionPlugin::class);
$ui?->getInterface()->getChoices();
$ui?->getDisplay()->getType();

$users->extend(CycleCollectionPlugin::class)
    ->entity(User::class)
    ->repository(UserRepository::class)
    ->mapper(UserMapper::class)
    ->scope(NotDeletedScope::class)
    ->end();
```

Stored under `'extend' => [PluginClass::class => payload]`. Nested `interface()` / `display()` `end()` returns the plugin; plugin `end()` returns the host node. `extend($class, $value)` stores `value` and returns the host.

Widget classes (`DropdownInterface`, `ImageDisplay`, …) are children of `UiDefinitionPlugin`, not of `Field` / `Relation`. Their setters and getters are strictly typed, and `setOptions()` / `getOptions()` operate atomically against each widget's typed state.

`searchable()`, `filterable()`, `sensible()`, `validation()`, `description()`, and `required()` stay on `Field`. Relation `cascade()` and `load()` stay on the relation.

Field `comment()` is removed; use `description()`.

## External schema metadata

Cycle collection class names (`entity`, `repository`, `mapper`, `scope`) live on `CycleCollectionPlugin`. ON\Data Session persistence, query loading, and `CommandExecutor` do not use them.

Relation `cascade()` / `load()` remain on the relation definition. Prefer `exclusive()` for owned-child delete-on-unlink behavior inside ON\Data.

Completing a single-key belongs-to relation with `end()` creates its missing local key field using the referenced field's type and the relation's nullability. An explicitly declared local field keeps its settings. A type mismatch reports both fields and their types.
