# Definition API

Use `Definitions` to configure your schema. Call `build()` to produce a validated, read-only `Registry` for queries, mapping and persistence. This is step S1 in [the read and write pipeline](./read-write.md).

| Operation | Editable source | Built snapshot |
|---|---|---|
| Look up a collection | `$definitions->getCollection('users')` | `$registry->getCollection('users')` |
| Collection type | `MutableCollection` | `Collection` |
| Read a field | `$users->getField('name')` | `$users->getField('name')` |
| Add or change a field | `$users->field('name')->required(true)` | Edit the source and build again |

`MutableCollection` extends `Collection`. Both implement `CollectionInterface`, so inspection code works with either. Runtime operations such as `query()`, `ScopeSet::with()` and `Session::identify()` reject editable collections with `UnbuiltDefinitionException`. Use the same registry instance for scope registration and queries because scopes use collection identity.

## Authoring and building

```php
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\MutableM2MRelation;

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
    ->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true)->end()
    ->relation('tags', MutableM2MRelation::class)
        ->collection('tags')
        ->innerKey('id')
        ->outerKey('id')
        ->through('post_tags')
            ->innerKey('post_id')
            ->outerKey('tag_id')
            ->end()
        ->end();

$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
$definitions->collection('post_tags')->primaryKey('post_id', 'tag_id')->field('post_id', 'int')->end()->field('tag_id', 'int')->end();

$registry = $definitions->build();

// Built runtime collection is read-only `Collection` with the generated `user_id` FK field; source does NOT have it.
$posts = $registry->getCollection('posts');
$posts->getField('user_id')->getGeneratedFromRelation(); // 'author'
$definitions->getCollection('posts')->hasField('user_id'); // false
```

### Cold build guarantees

- **Isolated working copy:** `Definitions::build()` runs on a detached snapshot of the source graph. Generated fields and build-time mutations exist only on the built `Registry`, never on the source `Definitions`.
- **Read-only runtime conversion:** Every mutable authoring node (`MutableCollection`, `MutableField`, `Mutable*Relation`, `MutableM2MThrough`, `Mutable*Plugin`, `Mutable*Display`, `Mutable*Interface`, and custom authoring subclasses) exports itself as its concrete read-only runtime class during `build()`. Authoring helper subclasses never leak into the built `Registry`.
- **Failure safety:** If `build()` throws a validation or relation error, the source `Definitions` and any previously built `Registry` instances remain completely untouched. Fix the source and call `build()` again.
- **Reusable source:** You can edit `Definitions` after `build()` and call `build()` again to produce a new, independent read-only `Registry`.
- **Navigation-only `end()`:** Calling `end()` on a mutable collection, field, relation, `MutableM2MThrough`, mutable plugin, or mutable UI widget only navigates to the owning node—it never generates fields or validates cross-collection references early.
- **Deterministic polymorphic build steps:** During `build()`, relations implementing `BuildableRelationInterface` run `prepareForBuild()` (to fixed point for chained generated FKs) and then `validateForBuild()`.
  - A single-key `MutableBelongsToRelation` creates its missing local FK field using the referenced field's type and the relation's nullability.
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

- **Authoring source:** `$definitions->toArray()` exports `['kind' => 'definitions', 'version' => 1, 'collections' => [...]]` (containing mutable authoring class discriminators) and restores via `Definitions::fromArray($data)`.
- **Built runtime cache:** `$registry->toArray()` exports `['kind' => 'registry', 'version' => 1, 'collections' => [...]]` (containing only read-only runtime class discriminators) and restores via `Registry::fromArray($data)`.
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
- Runtime restoration rejects any mutable authoring class discriminator (`MutableDefinitionInterface`) with `InvalidDefinitionClassException`, so warm caches can only hydrate read-only runtime nodes.
- Once hydrated, repeated lookups within the same `Registry` always return the same object instance (`===`), preserving stable node identity (for example for `ScopeSet`).
- `toArray()` always returns a fresh detached plain-data array with no PHP references; mutating the returned array never affects the `Definitions` or `Registry` instance.
- Untouched slots pass straight through on `toArray()` without being hydrated (while still validating plain-data safety).

## Plugins

Typed extras that are not part of the query/ORM kernel live on plugins. On mutable authoring nodes, `extend()` attaches or resumes a plugin on the host (`MutableCollection`, `MutableField`, or mutable relation). At runtime, inspect attached plugins with `hasPlugin($runtimeClass)` and `getPlugin($runtimeClass)`.

Pass a second argument to store a plain-data value on a read-only one-value plugin (`SoftDeletePlugin extends DefinitionPlugin`) and stay on the host. Omit the second argument and pass a mutable plugin class (`MutableUiDefinitionPlugin`, `MutableCycleCollectionPlugin`, or a custom `Mutable*Plugin`) to enter it and configure named properties or nested widgets.

```php
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Interface\MutableDropdownInterface;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;

$users = $definitions->collection('users');
$users->extend(SoftDeletePlugin::class, 'deleted_at');

$users->field('status', 'string')
    ->extend(MutableUiDefinitionPlugin::class)
        ->interface(MutableDropdownInterface::class)
            ->placeholder('Select status')
            ->choices(['draft' => 'Draft'])
            ->end()
        ->display(MutableRawDisplay::class)
            ->type('badge')
            ->end()
        ->end()
    ->end();

$users->extend(MutableCycleCollectionPlugin::class)
    ->entity(User::class)
    ->repository(UserRepository::class)
    ->mapper(UserMapper::class)
    ->scope(NotDeletedScope::class)
    ->end();

$registry = $definitions->build();
$ui = $registry->getCollection('users')?->getField('status')?->getPlugin(UiDefinitionPlugin::class);
$ui?->getInterface()?->getChoices(); // ['draft' => 'Draft']
$ui?->getDisplay()?->getType();      // 'badge'
$registry->getCollection('users')?->getPlugin(CycleCollectionPlugin::class)?->getEntity();
```

Plugins are stored under their runtime class key `'extend' => [RuntimePluginClass::class => payload]`. Nested `interface()` / `display()` `end()` returns the mutable plugin; plugin `end()` returns the host node. `extend($class, $value)` stores `value` and returns the host.

Widget classes (`DropdownInterface`, `ImageDisplay`, …) are read-only children of `UiDefinitionPlugin`, paired with mutable authoring subclasses (`MutableDropdownInterface`, `MutableImageDisplay`, …) on `MutableUiDefinitionPlugin`. Their setters and getters are strictly typed, `setOptions()` operates atomically during authoring, and built or restored registries expose only the read-only widget classes.

`searchable()`, `filterable()`, `sensible()`, `validation()`, `description()`, and `required()` stay on `MutableField` (with read-only getters on `Field`). Relation `cascade()` and `load()` stay on the relation.

Field `comment()` is removed; use `description()`.

## External schema metadata

Cycle collection class names (`entity`, `repository`, `mapper`, `scope`) live on `CycleCollectionPlugin` (authored via `MutableCycleCollectionPlugin`). ON\Data Session persistence, query loading, and `CommandExecutor` do not use them.

Relation `cascade()` / `load()` remain on the relation definition. Prefer `exclusive()` for owned-child delete-on-unlink behavior inside ON\Data.
