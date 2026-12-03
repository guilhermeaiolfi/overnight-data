# Definition API

`ON\Data` stores collection metadata in a single canonical `Registry` array. The public definition API is built around array-backed wrappers that read and write directly against that shared structure. This is shared step S1 in [`read-write.md`](./read-write.md).

## Overview

- `Registry` owns the collection definitions.
- A `Collection` owns fields, relations, and definition metadata.
- Child nodes such as fields, relations, and nested definition objects own their own defaults and nested arrays.
- Plugins attach extra typed data through `extend()` / `getPlugin()` (UI widgets, Cycle collection bridges, and custom plugin classes).
- Definitions are created through owner APIs such as `Registry::collection()`, `DefinitionInterface::field()`, and `DefinitionInterface::relation()`.
- `Key` represents simple and composite collection identities.

## Naming model

Registries restored from older exports preserve the raw `views` data on export. Definition lookups resolve collections.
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

## Canonical storage model

Canonical arrays are produced by the node class that owns them.

- `DefinitionNode::createDefinition()` merges explicit values over class defaults.
- Associative arrays merge recursively.
- List values replace existing lists instead of being appended.
- Fluent creation writes the complete canonical structure immediately.
- The owning node creates the final array slot before the wrapper instance exists.
- Wrapper instances bind directly to that final slot during construction.

## Export and restoration

`Registry::all()` returns the canonical master array.

- Export validates that stored state contains plain data only.
- Reads preserve canonical definitions. Looking up a collection with missing or non-array `fields` or `relations` initializes the affected slots to empty arrays.
- Runtime wrapper caches are never exported.
- `new Registry($registry->all())` restores the same canonical structure.
- Restored arrays must already be canonical and include any required class discriminators for custom stored nodes.
- `Registry`, field maps, relation maps, and single-child owners cache wrapper instances locally for repeated lookups.
- Repeated lookups within the same owner return the same wrapper instance.

## Computed many-to-many through collections

`through()` names the collection that maps a many-to-many relation's join table. When the collection has no explicit declaration, the registry exposes a computed collection. It uses that name as its table name, reads the join field types from the endpoint definitions, and uses the combined join fields as its composite key in field-name order.

```php
$users->relation('tags', M2MRelation::class)
    ->collection('tags')
    ->innerKey('id')
    ->outerKey('id')
    ->through('user_tag')
        ->innerKey('user_id')
        ->outerKey('tag_id');
```

The database schema must provide `user_tag` and enforce uniqueness for the combined join columns. A computed pivot uses scalar record key values. Declare the through collection explicitly for a custom table mapping, identity, fields, or join values that cannot serve as record keys. An explicit definition takes precedence. Multiple relations can share a computed collection when their endpoint mappings agree.

When both join mappings name the same through field, they bind one column. For example, map both endpoints' `tenant_id` to the pivot's `tenant_id` for a same-tenant link. Both endpoint values must agree when writing the link. Map to distinct through fields when the table stores both tenant values independently.

Computed collections are available through registry lookups. Exports store the relation and explicit collection definitions. Existing computed collection objects read their field and key metadata from the current mappings, including after a restore or a mapping edit.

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

Widget classes (`DropdownInterface`, `ImageDisplay`, …) are unchanged. They are children of `UiDefinitionPlugin`, not of `Field` / `Relation`.

`searchable()`, `filterable()`, `sensible()`, `validation()`, `description()`, and `required()` stay on `Field`. Relation `cascade()` and `load()` stay on the relation.

Field `comment()` is removed; use `description()`.

## External schema metadata

Cycle collection class names (`entity`, `repository`, `mapper`, `scope`) live on `CycleCollectionPlugin`. ON\Data Session persistence, query loading, and `CommandExecutor` do not use them.

Relation `cascade()` / `load()` remain on the relation definition. Prefer `exclusive()` for owned-child delete-on-unlink behavior inside ON\Data.

Completing a single-key belongs-to relation with `end()` creates its missing local key field using the referenced field type and the relation's nullability. An explicitly declared local field keeps its settings. A type mismatch reports both fields and their types.
