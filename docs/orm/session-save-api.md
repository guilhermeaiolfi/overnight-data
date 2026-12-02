# Session save API

ON Data persists through **bind → synchronize → write**. `flush()` performs synchronization for staged writes and tracked objects; `sync()` lets callers synchronize and validate earlier without writing. Explicit relation membership edits go through `$session->relation($owner, $relation)`. The necessary write steps behind these calls are in [`../read-write.md`](../read-write.md).

```text
update / create / remove            → register scalar/record lifecycle intent
relation($owner, $rel)              → edit relation membership (attach / detach / replace / set / clear / diff)
sync($object)                       → adopt RepresentationState + push scalar values into RecordState
sync()                              → apply pending intents + synchronize all tracked objects
flush()                             → apply pending intents + synchronize + write commands
```

Pending `update` / `create` intents live in `RepresentationIntentStore` until `sync($object)`, `sync()`, `relation()`, or `flush()` applies them. A root needs a supplied or tracked schema. A nested object can inherit its schema when a staged owning graph is attached, regardless of intent registration order. An unresolved intent raises `SyncException` before database writes; it is never silently ignored.

```php
$session->update($dto, $map);
$session->flush(); // no explicit sync required
```

Staging applies in memory before the flush transaction. If persistence fails, admitted writes and pending relation edits remain tracked for retry. The flush executor restores record identity, values, lifecycle, tracked field baselines, and relation state snapshots together. Explicit `sync()` does not write or commit.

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
| `identify($collection, $key)` | Existing row by key only — **no** field writes (`$key` may be a `Key`, field array, or scalar shorthand for single-column PKs) |
| Primary key on the projection / `->identity()` | Resolves **which** row for `update` — does not choose create vs update |

Explicit `update()` calls retain ordered PATCH semantics: when multiple staged DTOs patch the same field of the same row, the later patch wins, just as when each patch is explicitly synchronized before the next. This differs from independently editing two query-loaded writable objects: conflicting edits in a scalar sync batch raise `SyncException` instead of silently overwriting one another.

Optional root identity when the PK is not on the DTO:

```php
$session->update($dto, $map)->identity(['id' => 10]);
```

If both `identity()` and a readable PK on the DTO are present, they must agree.

Nested objects follow explicit lifecycle rules:

```php
$session->update($dto, $map);
foreach ($dto->images as $image) {
    $image->id ? $session->update($image) : $session->create($image);
}
$session->sync($dto);
$session->flush();
```

- When the **owner is created** (`create($dto, $map)`), its nested `ONE` / `MANY` graph is adopted and linked.
- When an **owner is updated** (`update($dto, $map)`), tracked children receive scalar PATCHes and newly created children (`create($child)` or newly assigned untracked objects) are adopted and linked, while omitting or reordering existing children on `$dto->posts` does **not** unlink or delete them.

During write admission, a child's staged `update()` or `create()` selects the lifecycle of its root record. Flat related sources on that child still default to Create; use the child's intent builder, such as `update($child)->update('manager')`, to patch a flat related source. Already-tracked children retain their existing binding unless an explicit schema or flat operation requires replacement.

## Flat related paths

```php
$session->update($dto, $map)
    ->update('profile')                 // PK on map / DTO
    ->update('profile', ['id' => 5])    // explicit key
    ->create('posts');                  // NEW related + relation add
$session->sync($dto);
$session->flush();
```

## Explicit relation edits (`relation`)

Use `$session->relation($owner, $relation)` to attach, detach, replace, set, clear, or inspect pending diffs (`RelationDiff`). Staged owners and targets (`create()` / `update()`) are auto-admitted; validation errors roll back the context snapshot cleanly:

```php
$session->relation($user, 'posts')
    ->attach($session->identify($posts, 12))
    ->detach($session->identify($posts, 15));

$session->flush();
```

Available operations on `RelationEditor`:

- To-many: `attach(object ...$targets)`, `detach(object ...$targets)`, `replace(iterable $targets)`, `clear()`, `diff(): RelationDiff`
- To-one: `set(?object $target)`, `clear()`, `diff(): RelationDiff`

Rules and guards:

- **Unloaded `HasMany` / `M2M` `detach()`:** Allowed without loading the collection first. For `HasMany` (and `HasOne` unlinks), the persistence planner attaches SQL ownership preconditions (`FieldMatchPrecondition` on PK joins or `RelatedRowPrecondition` on non-PK joins) so detaching a child owned by another row fails with `UnexpectedAffectedRowsException` and rolls back the transaction.
- **Unlink policy (`nullable` vs `exclusive`):** Unlink defaults to setting outer/inner foreign keys to `null` (or deleting through rows on `M2M`). Non-nullable non-exclusive `HasMany` / `HasOne` / `BelongsTo` unlinks raise `RelationPersistenceException`. Relations marked `exclusive(true)` mark unlinked children removed so flush deletes them.
- **`replace()` and to-many `clear()`:** Require the relation to be fully loaded on an existing owner (an unfiltered query load with no `where` / `limit` / `offset`, or a `NEW` owner). Re-fetching an owner with an unfiltered relation load upgrades a partial collection to full while keeping pending edits.
- **`HasOne` baseline requirement:** `set()` and `clear()` on an existing owner require a known baseline (either a loaded relation target or an unfiltered empty `HasOne` query load; filtered `HasOne` misses remain unknown). Swaps against `UNIQUE` foreign keys automatically unlink the previous target before linking the new one.

```php
// Delete the post row itself:
$session->remove($post);

// vs unlink from the user's posts relation (or delete if exclusive(true)):
$session->relation($user, 'posts')->detach($session->identify($posts, 12));
$session->flush();
```

## To-one set and clear

```php
$session->relation($post, 'author')->set($session->identify($users, 7));
$session->relation($post, 'author')->clear();
$session->flush();
```

## Identify

```php
$tag = $session->identify($tags, 3);         // scalar single-column PK shorthand, key-only, no query
$tag = $session->identify($tags, ['id' => 3]);
$session->relation($user, 'tags')->detach($tag);
$session->flush();
```

## Writable query export

```php
$user = $q->to(stdClass::class)->writable($session)->fetchOne();
// or: $q->to(UserRow::class)->writable($session)->fetchOne();
$user->name = 'Ada';
$session->sync($user); // optional early synchronization; flush also synchronizes
$session->flush();
```

Pending `update`/`create` intents, including schema overlays on tracked objects, and pending `$session->relation()` edits are applied by `flush()`.
