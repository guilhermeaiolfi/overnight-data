# Read and write pipeline

See the [session and phase contracts](orm/v2.md#boundaries), [representation schemas](orm/representation-schema.md) and [bound reads](query/bound-execution.md).

The [V2 audit](v2-audit.md) lists known deviations from these contracts. In particular, avoid passing an already tracked DTO to `Session::load()` for a different identity. A subsequent flush can overwrite the second row.

## Invariant

Persistence truth is the **record**, not the PHP object.

```text
database / query  →  record meaning  →  representation
representation    →  sync            →  record state  →  flush  →  database
```

Reads produce a representation over record meaning. Writes push that representation back into record state, then project record state to the database. If those two collapse into “the object is the row,” identity, partial updates, nested graphs, and conflict detection all break.

Writable mapping binds each child object to its input before the parent constructor runs. A constructor can reorder items even when two order items reference the same product. Tracking verifies that each mapped relation still contains the original objects exactly once, then uses the final order for its baseline. A replaced or missing child fails the read. This check applies only to fetched objects. External adoption continues to use supplied identities.

## The core in 16 classes

Follow one writable query from the top down. A session owns the store across reads and flushes.

| Responsibility | Classes | Example |
|---|---|---|
| Define the data | `Registry`, `Collection`, `FieldAliases` | Two logical names for one column share a value. |
| Describe the request | `SelectQuery`, `RepresentationSchema` | An order shows each item's quantity beside its product name. The schema identifies the owner of each field. |
| Fetch the rows | `SelectTranslator`, `Load` | The translator produces the database query. Each relation loader submits its rows to its load. |
| Hold confirmed data | `RecordStore`, `Record` | Two items can point to one product record and retain distinct quantities on their own records. |
| Build and track the result | `MapperManager`, `Session`, `TrackedRepresentation` | The mapper builds the DTO. The session tracks its schema, sources, and initial property values. |
| Flush edits | `Synchronizer`, `Attempt`, `CommandExecutor`, `Reconciler` | Changing one quantity updates its order item. After commit, reconciliation updates the participating representations. |

Two internal details explain why a record can know more than one query returned. `RecordRead` remembers which fields the current execution observed. It keeps no second copy of their values. `RelationOutputProcessor` uses the schema and starting record to build the public result, including ordered relation selections. A previously loaded value cannot fill in a missing selection.

## Shared — both directions

These exist before any fetch or flush. Every later step consults them.

| Id | What must happen | Why |
|---|---|---|
| S1 | Know what can exist | Collections, fields, relations, keys, and storage names are the vocabulary. Without them, neither a query nor a row has meaning. |
| S2 | Own one canonical meaning per value | Storage, wire, and PHP disagree about types. Something must round-trip through a single in-memory meaning, or reads and writes silently diverge. |

## Reads

Database → record meaning → user-facing object. Tracking is optional until the result must be writable. A read-only fetch stops at R9. Writable fetch continues to R10 on the same instance returned to the caller.

| Id | What must happen | Why |
|---|---|---|
| R1 | Declare which rows and members to fetch | The store has everything. You must name the source, the subset of fields and relations, and the filters, order, and page. |
| R2 | Keep result paths separate from fetch destinations | A flat `authorName` sits on the parent object; a nested `posts` is both a path and a load. Mixing shape with SQL/JOIN strategy makes identity and later writes wrong. |
| R3 | Carry provenance and identity if the result may be written | Later you must know which collection.field and which row a property came from. Expressions cannot reverse. A result without identity cannot be tracked. |
| R4 | Translate intent and active collection scopes into the storage language | The database does not understand field refs, relation refs, or collection scopes. (Custom `QueryExecutorInterface` implementations must honor `SelectQuery::getScopeContext()` if they bypass `SelectTranslator`.) |
| R5 | Convert bound literals to storage types | A PHP `true` is not necessarily how `active` is stored. Predicates must use the same conversion as written columns, or filters miss rows. |
| R6 | Execute and retrieve storage rows | Existing data only comes from the backend. This is the only step that actually reads the database. |
| R7 | Convert storage scalars to canonical PHP | Driver types are not the application meaning. The rest of the pipeline should see PHP values, not PDO leftovers. |
| R8 | Fold rows into the intended shape; hide identity-only columns | Joins multiply rows; separate queries arrive later. Hidden primary keys must exist for tracking but must not leak onto the user's object unless selected. |
| R9 | Materialize the user-facing representation | Callers want arrays, `stdClass`, or DTOs — not a raw bag of columns. |
| R10 | If writable: snapshot identity, values, and relation completeness on that same object | Without a baseline and load-knowledge (including restricted scope visibility), later sync cannot tell user-changed from never-loaded, or this object from a newer write of the same record. The object is not the source of truth — the snapshot is. |

### Reading through a representation

Use `$record->get($path, $dto)` and `$record->has($path, $dto)` for every selected path. Without a context, `$record->get($logicalField)` and `$record->has($logicalField)` read canonical shared fields on the owning record only. With a context, the schema resolves a public field to its source and logical name and never falls back to unselected canonical data. For example, `$product->get('quantity', $productDto)` follows the order item selected for that DTO. Two DTOs for the same product can resolve to different order items.

A selected collection returns an ordered list of records. A singular selection returns a record or null. A selected null (including an absent optional join) answers `has($path, $dto) === true`. An unselected path answers `has($path, $dto) === false` and throws `OutOfBoundsException` from `get()`. The record keeps each selection under a weak reference to the DTO. A store savepoint retains the first prior entry weakly and the first prior immutable shared state by reference. Rollback restores both on the same record. An outer abort also undoes attachments made by successful nested reads. Neither arbitrary DTO property edits nor external effects of user callbacks are reversible.

Field types must return canonical values with deep value semantics. Normalize mutable input, including objects nested inside arrays, before returning it from `toPhp()`. PHP's shallow `readonly` protection cannot undo mutation inside an object.

### Shared rows during assembly

A writable fetch enters one session store transaction before execution. Detached structured reads use a temporary store. A loader can supply an ID and enrich it later. `RecordRead` tracks which logical fields this fetch supplied, including unchanged values. It holds no second copy of the values. Missing fields remain distinct from explicit nulls. Conflicting aliases or repeated values abort the read.

A trusted loader can intentionally preload an authorized row. Only matches feed child references, selected order and coverage. A supplied owner key for `loadRelation()` is correlation input. It cannot confirm that owner. Independent descendants run after the shared input has been released.

Mapping binds each object to the actual source records before a parent constructor can reorder its children. If a constructor turns `'007'` into `'REF-007'`, the record confirms `'007'` and the object's baseline keeps `'REF-007'`. An unchanged flush has no update to send.

### Where a read ends

- A plain `select('id', 'name')->fetchAll()` returns arrays directly. A nested selection uses `RelationOutputProcessor` to bind contextual selections onto loaded records and materialize public arrays through `Record::has()` and `Record::get()`, keeping private keys out of the result.
- `to(Order::class)` maps the public values to DTOs. These objects need no session.
- `to(Order::class)->writable($session)` loads directly into the session `RecordStore`, binds contextual selections on the starting records, records each mapped instance's `(Record, context)` binding before its parent constructor runs, and attaches through `WritableResultHandler::attach()` without creating `FetchedRow` wrappers. External non-store `WritableResultHandler` producers (`records() === null`) continue to receive `FetchedRow` trees through `track()`. A failure in loading, mapping or attachment rolls back the whole operation.

### Sparse writes and on-demand schema extension

An edit can supply a field that the query omitted. For example, assume `UserDto` has a public `id` and a writable `name` with an initial value other than `'John'`.

```php
$query = $session->query($users)->select('id')->to(UserDto::class)->writable($session);
$user = $query->fetchOne(1);
$other = $query->fetchOne(1);
$record = $session->representations->recordOf($user);

$user->name = 'John';
assert(! $record->has('name', $user));

$session->flush();
assert($record->get('name', $user) === 'John');
assert(! $record->has('name', $other));
```

The PHP assignment is visible on `$user` immediately. During flush, synchronization compares mapped properties with their values at attachment. A detected edit to an authorized, unambiguously mapped writable field stages an update. On commit, only `$user` receives an extended `RepresentationSchema`. The original query and `$other` keep their original shape. If the query selected `name` but the executor omitted it, the same edit confirms the missing value using the existing schema.

A policy denial, validation failure or rollback preserves the edit for retry and leaves the confirmed selection unchanged. Hidden fields and properties, read-only mappings, unknown properties, and additional names for an already mapped field cannot extend the selection.

Untouched defaults produce no write. PHP cannot distinguish assigning the same default from leaving it untouched. Use an explicit `Session::update()` patch to force that write. Assigning any value to an uninitialized property, including `null`, is detectable.

## Writes

Intent → tracked records → relation effects → commands → storage. `update()` and `create()` declare lifecycle. `flush()` admits explicitly staged work, synchronizes tracked objects, then writes.

| Id | What must happen | Why |
|---|---|---|
| W1 | Separate lifecycle intent from primary-key presence | A DTO with an id is not automatically an existing row. Create, update, identify, delete, and unlink are different jobs. Guessing from the PK silently turns inserts into updates. |
| W2 | Bind the object to concrete records using provenance | One object can span many records (root + flats + nested). New records have no database key yet and still need a stable handle. Adoption is how a PHP value becomes tracked state. |
| W3 | Read current values off the representation | The object is allowed to drift. Nothing is persistable until you look at what the user actually has now. |
| W4 | Convert inbound values to canonical PHP | Wire/DTO types may not be persistable as-is. The record must store the same meaning that reads produced. |
| W5 | Reject stale overwrites | Two representations of the same record can disagree. Last-write-wins would silently lose the newer record value. |
| W6 | Apply scalar deltas to record state, not to SQL | Several objects may patch different fields of the same row. The persistable unit is the record. SQL is a later projection of that state. |
| W7 | Capture relation membership changes and how complete the collection is | Unloaded is not empty. Omitting a child from an array is only “remove the rest” if you loaded everyone. Unlink is not delete. |
| W8 | Turn relation intent into foreign-key or through-row effects | A relation is not a column. Someone must write join keys onto owner or child, or insert/delete pivot rows. |
| W9 | Fill generated values — PHP now, database after write | Identity and defaults often do not come from the user. PHP-owned values must exist before insert; database-owned values must be read back. |
| W10 | Order writes so dependents wait for generated keys | A new child cannot store `parent_id` until the parent insert returns. Temporary references must collapse before they hit the adapter. |
| W11 | Convert command values PHP → storage | Same conversion authority as reads, opposite direction. Adapters should not invent a second type system. |
| W12 | Execute as one transaction; validate affected rows | A half-written graph is worse than failing. Zero-row updates usually mean the identity was wrong. |
| W13 | Publish confirmed values to records and reconcile writable scalar projections | Each object needs the committed values and a matching baseline for its visible fields. Later local edits must survive. |
| W14 | Discard persistence-attempt results if the flush transaction rolls back | Generated values, clean transitions, baseline acknowledgments, and cleared relation diffs take effect only after commit. Admitted writes and pending edits remain available for retry. |

## Implementation

The [V2 guide](orm/v2.md#following-one-flush) follows one flush across phase boundaries. The session records edits in change sets. The record store only publishes confirmed writes. The latest reconciliation report identifies edits that occurred after capture and fields that could not be refreshed. A confirmed rollback keeps the batch available for correction and retry.

Use [the transaction tests](../tests/ORM/Persistence/TransactionalSessionTest.php) and [the retry tests](../tests/ORM/Persistence/SessionRollbackTest.php) to verify changes to these boundaries.
