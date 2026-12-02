# Writable SelectQuery Projections

Writable `SelectQuery` export is more than a convenient object shape. When data comes from a writable query export, the executed query itself is the field-target declaration. For objects that did not come from a query, use [`session-save-api.md`](./session-save-api.md) (`update` / `create` with `SelectQuery::projection()`).

This page explains how query selection provenance and hidden internal identity selections let ON Data route public object writes to the correct `RecordState` fields — including flattened related fields, nested relation items, and relation intent created after the query runs.

See also:

- [`../query/query-model.md`](../query/query-model.md) — query construction, selections, aliases, and result export
- [`../query/bound-execution.md`](../query/bound-execution.md) — bound execution, result modes, and the data runtime
- [`representation-schema.md`](./representation-schema.md) — recursive `RepresentationSchema` model and flat projection adoption
- [`persistence.md`](./persistence.md) — scalar sync, relation sync, command planning, and flush orchestration
- [`session-save-api.md`](./session-save-api.md) — `update` / `create` / `relation` / `remove` / `sync` / `flush` for non-query objects, explicit relation edits, and flat overlays

## Core concept

A writable query projection is not just an object export. It carries provenance:

```text
public object field
  -> selected field/expression provenance
  -> concrete RecordState
  -> writable field target
```

For example:

```text
$user->profileName
  -> profiles#5.name
```

The public object does not need to expose `profile_id`. Assemble writes the hidden source id (`profile.id`) onto the identity overlay that `track()` receives. Root `SelectionTag::INTERNAL` / `SQL_ONLY` keys are masked from public array and object results on the fast path and `iterate()`; they are not the identity bus.

When a writable projection is created by `SelectQuery`, the query is the field-target declaration.

Writable export requirements:

- `to(stdClass::class)` or `to(MutableDto::class)` (concrete, non-readonly, mutable public properties)
- an explicit `Session` is required (`Session` implements `WritableResultHandler`; that is the Query↔ORM bridge)
- the returned object is what Session tracks (same identity)
- **identity must be in the identity overlay** — select the collection primary key (copied onto the overlay), or use a shape that already loads it (for example a flattened related field whose assemble backfills a hidden source id). `writable()` does not add identity columns. Results without identity are never tracked
- hydration and sync use the session's Mapper gateway to read scalar fields and relations. Hydration captures visible scalar baselines, and sync reads current values
- selection aliases and schema paths must match the names exposed by the Mapper. `MapFrom` can match the alias during export, and `MapTo` or a custom mapper can expose the alias during reads
- `map($object, gateway: $gateway)->shallow()->to([])` reads one object level and preserves nested values as written. The session tracks the exact object instances exposed as `ONE` targets and `MANY` items
- `prepare()` returns a `WritablePreparation` token (concretely `QueryRepresentationPlan`); the query holds it for that fetch and passes it to `track()`
- one schema is compiled per fetch operation and reused across rows
- each object still gets its own `RepresentationState`

## Flattened ToOne update

A user object can expose a related profile field flattened directly onto it:

```php
use ON\Data\ORM\Session;
use stdClass;

$session = new Session($executor);

$u = $runtime->query($users);

$user = $u
    ->select(
        $u->id,
        $u->name,
        $u->profile->name->as('profileName'),
    )
    ->to(stdClass::class) // or a mutable DTO with public $id, $name, $profileName
    ->writable($session)
    ->fetchOne();

$user->profileName = 'Updated public profile';

$session->sync($user);
$session->flush();
```

Intended internal meaning:

```text
$user->id
  -> users#1.id

$user->name
  -> users#1.name

$user->profileName
  -> profiles#5.name
```

`flush()` updates `profiles.name`, not `users.name`.

The query/projection adopter must have enough identity in the identity overlay to resolve `profiles#5`. Flattened related fields get Implicit source primary-key paths (such as `profile.id`) on the schema; assemble fetches those onto the overlay when the shape needs them, with or without `writable()`. If that identity is missing from the executed result, tracking throws rather than guessing the target row or treating the object as new. `writable()` does not add those columns.

## Nested flattened related field

The same flat-writable rules apply recursively on nested relation items. A posts branch can project a grandchild field onto each post without nesting an `author` container:

```php
$u = $runtime->query($users);

$user = $u
    ->select(
        $u->id,
        $u->name,
        $u->posts->select(
            $u->posts->id,
            $u->posts->title,
            $u->posts->author->name->as('authorName'),
        ),
    )
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$user->posts[0]->authorName = 'Updated author';

$session->sync($user);
$session->flush();
```

Intended meaning: `authorName` writes to `authors.name` for the author row identified by the hidden schema path (`author.id`) on the posts-level identity overlay. Those keys stay off the public nested objects. Attach walks the posts-level schema once: bind posts + author sources from the nested overlay, then continue into any loaded relation children.

## Existing relation item from query

An existing related object can come from another writable query, then be attached to a tracked relation explicitly through `$session->relation()`:

Assume `$user` was already loaded from a writable query:

```php
$p = $runtime->query($posts);

$post = $p
    ->select($p->id, $p->title)
    ->where(x()->eq($p->id, 'post-1'))
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$session->relation($user, 'posts')->attach($post);
$session->flush();
```

Modifying an existing DTO's array property (for example appending or omitting existing items in `$user->posts`) does not implicitly link or unlink already-existing rows on `sync()`/`flush()`; `$session->relation($user, 'posts')` is the explicit relation membership API (`attach`, `detach`, `replace`, `set`, `clear`). Re-fetching `$user` with a full relation load upgrades `ToManyRelationState` (or `ToOneRelationState`) baselines while preserving pending `$session->relation()` edits.

## New relation item added to queried object

A queried/tracked user can receive a brand-new child object through its relation schema when `update($user)` / `sync($user)` runs:

```php
$u = $runtime->query($users);

$user = $u
    ->select($u->id, $u->name)
    ->posts
    ->select('id', 'title')
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$post = new stdClass();
$post->id = 'post-1';
$post->title = 'First post';

$user->posts[] = $post;

$session->sync($user);
$session->flush();
```

Explanation:

```text
The user is tracked.
The posts relation schema gives the context for the new object.
The new object is discovered by sync().
Untracked related objects default to NEW even with an application-assigned primary key.
```

Primary-key presence is data, not lifecycle intent. A newly attached plain object discovered through an explicit relation schema is adopted as `NEW`, even when it already contains a readable primary-key value. Duplicate application-assigned keys are planned as inserts and should fail at the database constraint level rather than being silently converted to updates. Omitting an existing post from `$user->posts` does not detach or delete it; use `$session->relation($user, 'posts')->detach(...)` or `->replace([...])` explicitly.

## Existing key-only relation item

Use `identify()` when the developer only wants to refer to an existing row by key:

```php
$session->relation($user, 'posts')->attach($session->identify($posts, 'post-1'));
$session->flush();
```

Explanation:

```text
Use identify() when the developer only wants to refer to an existing row by key.
This does not require querying the row and does not imply scalar updates.
```

`Session::identify($collection, $key)` attaches a representation to an existing row known by key without querying (accepting a scalar shorthand when the PK has one column, as well as `Key` or field arrays). Without a representation it creates a key-only `stdClass` using same-name primary-key paths. The resulting record is clean, not new or dirty, and can be reused for explicit relation linking, deletion, or unlinking.

Use `Session::update($object)` when you already have a real object shape and want graph sync to PATCH an existing row. Use `identify()` when only the key matters and no field writes should happen.

## M2M example

The same provenance model applies when `user.posts` is a many-to-many relation. Scalar field provenance comes from the post projection; explicit relation edits (or newly created nested children on `create` / `update` / `sync`) drive through-row writes.

### New M2M item discovered through a queried user

```php
$u = $runtime->query($users);

$user = $u
    ->select($u->id, $u->name)
    ->posts
    ->select('id', 'title')
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$post = new stdClass();
$post->title = 'New M2M post';

$user->posts[] = $post;

$session->sync($user);
$session->flush();
```

### Existing M2M item from query

```php
$p = $runtime->query($posts);

$post = $p
    ->select($p->id, $p->title)
    ->where(x()->eq($p->id, 'post-1'))
    ->to(stdClass::class)
    ->writable($session)
    ->fetchOne();

$session->relation($user, 'posts')->attach($post);
$session->flush();
```

For M2M:

```text
Scalar field provenance comes from the post projection.
Relation intent comes from $session->relation($user, 'posts')->attach($post) (or detach / replace / clear).
Flush inserts/updates any dirty post record and inserts/deletes the through row as needed.
```

## Boundary: queried projection versus new flat scalar

`SelectQuery` solves field targets for data it selected. It does not magically make a brand-new flattened scalar into a new related record.

This is not enough by itself:

```php
$user->newPostTitle = 'New post';

$session->sync($user);
```

There is no concrete post item and no relation item identity. Use the session save API to supply that identity:

```php
$extra = $runtime->query($users)
    ->select($u->posts->title->as('newPostTitle'))
    ->projection();

$session->update($user, $extra)->create('posts');
$session->sync($user);
```

A writable query projection can update fields whose provenance the query declared. It can also admit new related objects through explicit relation schemas on a tracked root. Flat overlays that need a new related record use `update`/`create` with `SelectQuery::projection()` — see [`session-save-api.md`](./session-save-api.md).

## Rules

```text
Data came from writable SelectQuery:
  query provenance + hidden identities can create field targets.

New entity-shaped related object added to a tracked relation:
  relation schema gives context; object defaults to NEW.

Existing object came from writable SelectQuery:
  already tracked; link or unlink it explicitly via $session->relation($user, 'posts')->attach($post) / detach($post) / replace([...]).

Existing key-only row:
  use identify(collection, key).

Brand-new flat scalar that did not come from a query:
  use Session::update/create with SelectQuery::projection() — see session-save-api.md.
```

## Related reading

- [`../query/query-model.md`](../query/query-model.md)
- [`../query/bound-execution.md`](../query/bound-execution.md)
- [`representation-schema.md`](./representation-schema.md)
- [`persistence.md`](./persistence.md)
- [`session-save-api.md`](./session-save-api.md)
