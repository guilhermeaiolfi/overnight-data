# Session save API

> **Legacy reference.** This page describes the original session and its extensions. For the default session on this branch, see the [V2 runtime](v2.md#public-runtime).

ON Data persists through **bind → synchronize → write**. `flush()` performs synchronization for staged writes and tracked objects; `sync()` lets callers synchronize and validate earlier without writing. The necessary write steps behind these calls are in [`../read-write.md`](../read-write.md).

```text
update / create / remove            → register intent / mark record removal
relation($owner, $relation)         → edit relation membership explicitly (RelationEditor)
sync($object)                       → adopt RepresentationState + push scalar values into RecordState
sync()                              → apply pending intents + synchronize tracked scalar values
flush()                             → apply pending intents + synchronize + write + reconcile
```

Pending `update` / `create` intents live in `RepresentationIntentStore` until `sync($object)`, `sync()`, or `flush()` applies them. A root needs a supplied or tracked schema. A nested object can inherit its schema when a staged owning graph is attached, regardless of intent registration order. An unresolved intent raises `SyncException` before database writes; it is never silently ignored.

```php
$session->update($dto, $map);
$session->flush(); // no explicit sync required
```

`sync()` without an object and `flush()` admit pending intents as one atomic batch in memory before persistence. If any intent fails admission, the entire batch stays pending and the session restores any records, representations, and relations changed during admission. Explicit `sync()` does not write or commit. Once the batch is admitted, a persistence failure leaves those writes tracked for retry. Generated values, clean transitions, baseline acknowledgments, and cleared relation diffs take effect only after commit.

## Scalar values after commit

Two writable projections of one record can have different property names. After a successful flush, the session publishes confirmed scalar values to each eligible projection before calling `afterCommit`.

```php
$user = $runtime->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
$query = $runtime->query($users);
$card = $query->select($query->id, $query->name->as('displayName'))
    ->to(stdClass::class)->writable($session)->fetchOne(1);

$user->name = 'Marina';
$session->flush();
// $card->displayName is now 'Marina'. A second flush has nothing to write.
```

An array PATCH against the same identity also updates both objects. Each projection keeps its own shape. Visible generated fields such as an ID can be populated on creation. Hidden keys stay hidden, computed expressions keep their previous result, and relation lists are left alone. Reconciliation does not issue refresh queries.

`sync()` alone leaves other objects unchanged. If you edit a property after synchronization, for example in `beforeCommit`, the session preserves that edit for the next flush. A rollback leaves the other projections unchanged and the pending write available for retry.

## Array inputs

Pass the values first, as with a DTO. Pass a collection to infer fields and nested relations, or a writable representation schema to supply the shape explicitly.

```php
$session->create([
    'title' => 'First post',
    'comments' => [['body' => 'Hello']],
], $posts);
$session->update(['bio' => null], $authors)->identity(['id' => 7]);
$result = $session->flush();
```

Array writes take a snapshot of the record structure. The session retains the generated object graph until admission or `clear()`. Changes to the caller's array do not edit pending fields. Read generated keys from the corresponding executed writes in the flush result. A field omitted from an update is untouched. Passing `null` writes a scalar null.

Use a record for a to-one relation and a list of records for a to-many relation. Only relation keys cause recursion. Nested records follow ordinary Session creation semantics, including the existing baseline rules for to-one edits. Omitted relations and empty lists do not clear links. Use the relation editor for explicit removals. When inferring a schema, siblings can have different fields and nested relations. Explicit schemas retain their own rules for missing relations.

An ID in nested data does not request an update. Use an explicit child update after verifying ownership. An occupied `HasOne` rejects a nested create. See the [runtime guide](../runtime.md#writes) for explicit replacement and request authorization.

## Shape: `RepresentationSchema`

```php
$map = $runtime->query($users)
    ->select($u->id, $u->name, $u->profile->name->as('profileName'))
    ->projection(); // compile only — no execute; root collection is on $map

$session->update($dto, $map);
$session->sync($dto);
$session->flush();
```

Reuse a tracked object's schema:

```php
$session->update($inbound, $session->schemaOf($loaded));
$session->sync($inbound);
$session->flush();
```

## Lifecycle

| Call | Meaning |
|------|---------|
| `update($obj, ?$schema)` | Existing row: adopt by key, then **PATCH** present DTO/map fields (dirty when non-key fields are present). Omitted properties are not writes; explicit `null` is a write. Missing related source records follow `skipWhenMissing`, not this PATCH rule. |
| `create($obj, ?$schema)` | New row |
| `identify($collection, $key)` | Existing row by `Key`, key array, or scalar single-field PK — **no** field writes |
| `relation($owner, $name)` | Explicit relation editing & diff inspection via [`RelationEditor`](../../src/ORM/Relation/RelationEditor.php) |
| Primary key on the projection / `->identity()` | Resolves **which** row for `update` — does not choose create vs update |

Explicit `update()` calls retain ordered PATCH semantics: when multiple staged DTOs patch the same field of the same row, the later patch wins, just as when each patch is explicitly synchronized before the next. This differs from independently editing two query-loaded writable objects: conflicting edits in a scalar sync batch raise `SyncException` instead of silently overwriting one another.

Optional root identity when the PK is not on the DTO:

```php
$session->update($dto, $map)->identity(['id' => 10]);
```

If both `identity()` and a readable PK on the DTO are present, they must agree.

Nested objects use the same verbs (lifecycle only until the owning graph is admitted by `sync` or `flush`):

```php
$session->update($dto, $map);
foreach ($dto->images as $image) {
    $image->id ? $session->update($image) : $session->create($image);
}
$session->sync($dto);
$session->flush();
```

During write admission, a child's staged `update()` or `create()` selects the lifecycle of its root record. Flat related sources on that child still default to Create; use the child's intent builder, such as `update($child)->update('manager')`, to patch a flat related source. A child without a staged intent defaults to Create even when its owner is updated.

When adopting an owner graph:
- `create($owner, $schema)` links nested children (new or existing) into the owner's relations.
- `update($owner, $schema)` adopts nested child DTOs into the session and links **newly created** children only; updating an existing child DTO writes its scalar patch without attaching or removing other members.
- Already-tracked objects without a pending intent/schema do not walk relation properties on `sync()` or `flush()`.

## Explicit relation edits (`Session::relation()`)

Relation writes are explicit through `Session::relation($owner, $relation): RelationEditor` — mutating DTO array/object properties on tracked objects never triggers implicit attaches, replacements, or clears.

`Session::relation()` accepts a tracked DTO (including flat projections), a staged `create()` / `update()` DTO, a managed `RecordState`, or the builder returned by `create()` or `update()`. Pass a builder to `attach()`, `detach()`, `set()`, or as an element of `replace()` to use its representation as a target. Builders work with both array and DTO inputs. A raw array passed as a relation target is a primary key.

```php
$author = $session->create(['name' => 'Ada'], $authors);
$session->relation($author, 'posts')
    ->attach($session->create(['title' => 'Notes'], $posts));
$session->flush();
```

Use a builder with the session that staged it. After the session admits the write intent, the builder can be reused for relation edits while its representation remains tracked with that intent. `clear()` invalidates builders, even if you stage the same DTO again. Staging a new write intent for the representation after admission supersedes the previous builder.

If the session cannot open the editor for a staged owner, the owner's intent stays pending. Each mutation runs atomically, so an invalid target or relation baseline rolls back that edit. `flush()` synchronizes scalar changes and checks whether the staged relation edits can be persisted together. If flush fails, the staged edits remain pending so you can correct them and retry.

```php
// To-many (HasMany / M2M)
$session->relation($user, 'posts')
    ->attach($post)       // builder, RecordState, tracked/staged DTO, Key, key array, or scalar PK
    ->detach(12);         // unlink only

$session->relation($user, 'tags')
    ->replace([1, 2, 3]); // requires fully loaded collection (or a brand-new owner)

// To-one (HasOne / BelongsTo)
$session->relation($user, 'profile')->set($profile); // HasOne on existing owner needs known baseline
$session->relation($post, 'author')->clear();        // BelongsTo allows clear() without loading baseline

// Inspect pending relation changes
$diff = $session->relation($user, 'posts')->diff(); // RelationDiff: getAdded(), getRemoved(), isCleared(), hasChanges(), isEmpty()
```

Note the distinction between unlinking and row deletion:
- `$session->relation($user, 'posts')->detach(12)` unlinks the child (nulls foreign keys on nullable relations, deletes through-rows on M2M, or removes on exclusive `HasMany`).
- `$session->remove($postDto)` marks the tracked post for deletion. Pass the DTO or a managed `RecordState` to `remove()`. Builder support applies to relation edits.

## Flat related paths

```php
$session->update($dto, $map)
    ->update('profile')                 // PK on map / DTO
    ->update('profile', ['id' => 5])    // explicit key
    ->create('posts');                  // NEW related + relation add
$session->sync($dto);
$session->flush();
```

## Identify

```php
$tag = $session->identify($tags, 3); // scalar single-field PK shorthand (or ['id' => 3] / Key)
$session->relation($user, 'tags')->detach($tag);
$session->flush();
```

## Writable query export

```php
$user = $q->to(stdClass::class)->writable($session)->fetchOne();
// or: $q->to(UserRow::class)->writable($session)->fetchOne();
$user->name = 'Ada';
$session->relation($user, 'posts')->detach($user->posts[0]);
$session->sync($user); // optional early scalar synchronization; flush also synchronizes
$session->flush();
```

Pending `update`/`create` intents, including schema overlays on tracked objects, are applied by `flush()`. Keep `sync($object)` when early scalar validation or staged graph admission is useful. Relation edits always go through `$session->relation(...)` (or nested `create()` / `update()` adoption graphs).
