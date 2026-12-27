# Proposal 0006 — Direct loading and RecordStore transactions

**Implemented on the direct-loading branch.** See the [living read pipeline](../../read-write.md) for current behavior. The original investigation and baseline measurements follow.

## One place to read a value

`RecordStore` owns the data for a structured fetch. A `Record` is the stable identity through which a consumer reads a value. The consumer supplies the selection and its context every time. The same call works for a shared price, a filtered relation or a computed result.

```php
// Contextual representation reads, with names resolved against this context's schema.
$record->get('price', $context);
$record->get('images', $context);
$record->get('firstImage', $context);
$record->has('firstImage', $context);
```

The required context applies to **representation reads**. Internal key extraction, indexing and persistence still operate on canonical logical fields without a DTO. The schema caches the public path to logical source binding. The caller must never choose a storage strategy or try a second lookup.

| Kind of information | Owner | Example |
|---|---|---|
| Shared across representations | Replaceable, immutable `SharedState` on the record | Logical fields, confirmed key and deletion flag |
| Specific to a context | One lazy `WeakMap<object, array>` on the record, indexed by execution or DTO | Selected relation members, order, coverage, expression results |
| Values observed on the mapped object | ORM projection baseline | A constructor turned the confirmed code `007` into `REF-007` |

The record stays the same PHP object across changes and rollback. Installing a new shared state changes what all record references see. Reconciliation updates the projections exposing those fields subject to their write policies and pending local edits. A contextual change is limited to its binding and owner.

Allocate the weak map only when a record receives its first contextual value. Its entries are ordinary arrays. There is no need for a separate `LiveNode`, `LiveValue` or `LiveState`. Keep them out of shared field enumeration, unique keys, indexes and scalar write commands. The ORM uses its baseline to detect later edits. A baseline must never supply missing query data.

### Example with two projections of one post

```text
Post #1
  SharedState     id = 1, price = 120
  WeakMap
    Execution A   images = [#14, #15, #16]   cover = #15   firstImage = #14
    DTO A         images = [#14, #15, #16]   cover = #15   firstImage = #14
    DTO B         images = [#16, #15]                      firstImage = #16
```

Each image number stands for a direct reference to a canonical `Record`. The two selections use different ordering or filters. Updating image #14's URL is a shared change. Replacing DTO A's selection leaves DTO B's selection alone. A reference preserves the selected identity while its target's fields can change. During rollback, each changed target restores its own shared state.

- All selected relations are contextual, including unrestricted HasMany and HasOne. Store indexes answer which records currently match a key. A selection records what this execution observed. A later index lookup cannot reconstruct a filtered empty result, a winner or an ordered page.
- A single association holds a record or explicit null. A collection holds ordered references, possibly an empty list. Retain the coverage and source bindings needed to interpret the selection. Direct references support records without generated IDs. A scalar projection of an ID remains a scalar.
- The array belongs to one context and is indexed by resolved binding. Distinguish aliases, positions and source paths when one execution reaches the same target more than once. Two order items can reference one product and still have separate quantities. Follow their existing membership records. Preserve positions for keyless results. No additional occurrence object or node hierarchy is required as a source of truth.
- The schema determines the source before lookup. Distinguish an unselected binding from a selected null or empty list. When a context expires, release its entries. Never fall back to a similarly named shared field, another context or a physical column. Keep authorization and selection checks in force even if the store already knows a value.
- Use the per-fetch execution during assembly. A reusable query can run twice. A native array needs the execution only until materialization. For objects, associate the relevant entries with the exact mapped DTO before releasing the execution. Equivalent arrays can share storage through PHP copy-on-write. Avoid retaining the context through a value, cache or undo callback.

## Transaction contract

Extend `RecordStore::atomic()` with **one rollback scope for the whole load**, including mapping and attachment. Mutations are visible immediately through held references. Reentrant operations on this store participate in that scope. It provides no isolation for independent concurrent work and no database snapshot across statements. Keep the existing guard against flushing during a record operation.

Save the previous contents only on the first change to each entry in a savepoint. Avoid cloning the store, the records or the whole weak map.

| Change | Retain until the scope resolves | On rollback |
|---|---|---|
| Shared fields, key, deletion | Previous `SharedState` reference per record | Reinstall it on the same record |
| Contextual values | Previous array or an explicit absence marker per (record, context), keyed weakly | Restore the entry if the owner survives, or remove a newly created entry |
| Membership, indexes and coverage | Enough information to recover identities, order, key tuples, lazy index definitions and coverage | Undo inserts, removals and moves, including externally supplied records |
| Tracking created or changed by loading | ORM-owned undo for attachments, reverse lookups and affected baselines | Detach newly tracked DTOs and restore previous bindings and baselines |

An outer change A → B followed by inner changes B → C → D needs only A and B. Inner failure restores B. Inner success preserves the earliest state the parent needs, including entries first touched in the child. Outer failure restores A. Sibling scopes must take independent snapshots. Discard all transaction history at outer commit or rollback. There are no global revisions, redo logs or retained chains of previous states.

A fresh execution whose entire lifetime ends on failure can simply be discarded. A nested savepoint modifying a surviving execution still needs undo. The same applies to DTOs retained by the caller. Weak keys control lifetime and do not perform rollback.

### What happens to a DTO edit?

If a loader changes DTO A's recorded winner from #14 to #13 and then fails, the store must again return #14 for A. DTO B keeps #16. If application code directly assigns a PHP property, the store never sees that assignment. A rollback does not rewind arbitrary DTO properties, constructors or other user code. In particular, [edits must survive a failed flush for retry](../../../tests/ORM/Persistence/TransactionalSessionTest.php). [FirstOfMany](../../../src/Definition/Relation/FirstOfManyRelation.php) is a read-only derived selection. Change its underlying association or child to affect the winner.

## Direct loading

```text
Database or loader input → RecordStore → schema-guided mapping → representation
                                                              ↳ track if writable
```

1. A writable structured fetch uses the session store. A detached structured fetch uses a temporary store and can discard it on failure. Keep plain scalar reads and streaming inexpensive.
2. Loaders contribute canonical logical fields and contextual associations directly. Keep relation-specific behavior in definitions and loaders. Continue to separate [fetch strategy from representation paths](../decisions/0002-fetch-loadbranch-vs-place-schema.md). The store remains independent of concrete relations, SQL and DTO classes.
3. Record which fields each execution observed, including unchanged values. If a managed label is A and two loaders supply A and B, the second observation conflicts even though the first caused no mutation. Compare aliases in canonical PHP, preserve null versus missing and match alternate or composite keys without importing older unselected fields.
4. Correlate each level before loading descendants. A supplied owner key is correlation input. Trusted loaders may preload authorized canonical rows. Only matched rows contribute to membership, coverage and descendants.
5. Bind each child to its sources before the parent constructor can reorder it. Validate that each required child survives exactly once. Keep the actual mapped values and final order as the ORM baseline. On any failure unwind the entire scope.

Session reads now bind contextual selections directly on canonical records using the same layout as tracked DTOs, materialize public arrays through `Record::has()` / `Record::get()`, and attach mapped DTOs through `WritableResultHandler::attach()` without constructing `FetchedRow` trees. External non-store producers can still export logical input through `FetchedRow` and `track()`. `RecordRead` tracks observed field names. The session has no separate row batch, result-record wrapper or observation buffer. Flush attempts continue to isolate uncommitted database writes.

## Implementation checkpoints

1. ORM attachments, reverse indexes and relation baselines participate in nested store savepoints.
2. Ingestion validates one expanded candidate before installing immutable shared state. Field types own value semantics.
3. `Record::get()` and `Record::has()` resolve selected paths through weak contexts. Rollback keeps the earliest entry for each owner and record.
4. Structured reads load directly into the destination store. Known-key loads use the supplied tuple only for correlation. See [loader responsibilities](../../query/relation-loading.md#observations-for-writable-results).

### Verification across steps

Review the diff, run `composer check` and commit each functional step locally. Keep measurements comparable with the [baseline](#measurements). Run `php benchmark/record_transactions.php` for store changes, `php benchmark/shared_rows.php` for the complete read and `composer bench:mapping` for mapper changes. Compare cold and populated sessions, query count, median and tail latency, peak heap and retained memory after repeated success, failure and context release. Hold the number of managed identities fixed when checking for leaked transaction history. Session retention of new identities is a separate concern.

Compare incremental index repair with the current rebuild on failure before choosing a strategy. Restore order, keys and coverage even when records exchange unique tuples. Measure the cost of keeping repair metadata on successful reads as well as the cost of undo. The prototype measurements below do not settle this choice.

## Research background

- [SQLite savepoints](https://www.sqlite.org/lang_savepoint.html) let an outer rollback undo a successful inner scope. The [rollback journal](https://www.sqlite.org/atomiccommit.html) preserves previous contents. Apply the nesting rule to records, indexes and tracking together.
- [InnoDB](https://dev.mysql.com/doc/refman/8.4/en/innodb-multi-versioning.html) distinguishes undo for inserts from undo needed by readers of older versions. A fresh record often needs only removal and restoration of its initial empty state. A caller-supplied record can already have fields or a key. Preserve those even if it was outside the store.
- [DuckDB](https://duckdb.org/2024/10/30/analytics-optimized-concurrent-transactions.html) discusses in-place changes, undo buffers and the cost of version checks. Visibility for concurrent snapshots adds work to reads. A single live view can keep ordinary record getters independent of history.
- [SQLite changesets](https://www.sqlite.org/sessionintro.html) capture the net effect of changes and support inversion. This gives an alternative to preserving every edit. For example, an insert followed by removal can cancel out at commit. Inside a savepoint, intermediate states can still be required.
- [Event sourcing](https://learn.microsoft.com/en-us/azure/architecture/patterns/event-sourcing) retains an ordered stream and uses snapshots to limit reconstruction cost. That model suits audit or arbitrary historical queries. Here the live records must remain authoritative. Replaying a loader, SQL or a DTO constructor could produce a different result or repeat side effects. Any redo should apply captured data changes.

The former `RecordHistory` removed in `b11e3197` stored field snapshots per record revision for synchronization. It did not provide a common rollback point for indexes, membership or object bindings. Reintroducing it unchanged would leave that problem open. A record revision also cannot express the difference between the confirmed code `007` and a constructor's baseline `REF-007`.

### Alternatives if requirements change

| Strategy | Cost and consequence for this store |
|---|---|
| Snapshot the store on entry | A shallow array copy shares mutable records. Copying the objects breaks references held by callers unless rollback also restores the original instances. Even preserving a collection array can cause a full copy when a single element is removed. Measure this on the current eviction path. |
| Private overlay or immutable branch | Easy discard and independent readers. Ordinary lookups need to select a view, and a held record reference needs explicit visibility semantics. Reconsider if concurrent readers require isolation. |
| Per-record version chains | Older readers can walk just one record's history. Keeping them consistent also requires versioned membership and indexes, plus pruning once readers release their snapshots. [Wu et al.](https://www.vldb.org/pvldb/vol10/p781-Wu.pdf) compare storage, indexing and collection of old versions in memory. |
| Ordered log with savepoints | Live reads use the current record. Rollback walks changes in reverse. Log size depends on actual changes and how often savepoints prevent coalescing. The index strategy determines whether rollback also scans untouched data. |

## Measurements

### Direct loading on PHP 8.3.13

One local comparison against the archived source at `0dc5f1d5` used the same [shared-row workload](../../../benchmark/shared_rows.php), vendor tree and PHP CLI. Both versions fetched 201 orders and 402 items in five statements. Each time is the median of 21 measured fetches. Each peak is the maximum additional PHP heap during a fetch.

| Result | Previous ms | Direct ms | Previous peak bytes | Direct peak bytes |
|---|---:|---:|---:|---:|
| Arrays | 18.84 | 22.08 | 1,362,712 | 2,441,760 |
| Generic objects | 49.80 | 52.45 | 1,984,312 | 3,062,800 |
| Detached DTOs | 54.26 | 59.61 | 1,370,104 | 2,448,592 |
| Writable DTOs | 139.55 | 140.62 | 9,173,072 | 8,989,504 |

Writable latency was close in this run. Detached assembly pays for temporary record identities, indexes and weak selections. This remains a performance cost. [Repeated reads](../../../tests/ORM/Representation/ObservedSelectionTest.php) check that successful and failed loads release DTOs while a session and an earlier selection stay alive.

The current transaction benchmark's `batch` label measures direct ingestion with observation checks. Its `checkpoint` case retains shared-state references. With ten writes against 10,000 existing rows, the local atomic measurement was 0.092 ms and 7.5 KiB. Aborting took 37.75 ms because rollback still rebuilds the indexes.

### Original experiments

The original measurements used revision `e89de733`. Run `php benchmark/record_transactions.php` from the repository root. [The benchmark](../../../benchmark/record_transactions.php) interleaves variants with two warmups and eleven timed samples per variant. Results below use the median of three process medians and largest incremental PHP memory peak on Windows, PHP 8.3.13 CLI. Input setup and verification are excluded. PHP heap peaks are relative to the start of each operation, not process RSS or lifetime allocations. Timings varied between runs. Use these results to choose experiments. They are not regression thresholds.

### Real store

Each row has a primary key, indexed owner and price. Updates move rows to a different owner. The failed cases include ingestion, throwing and restoration. The benchmark verifies count, membership, identity and value afterward.

| Starting rows | Rows written | Operation | Median ms | Peak KiB |
|---:|---:|---|---:|---:|
| 0 | 1,000 | Direct, no rollback | 8.31 | 2,245 |
| 0 | 1,000 | Atomic | 9.53 | 3,901 |
| 0 | 1,000 | Batch inside atomic | 11.56 | 4,224 |
| 1,000 | 1,000 | Direct, no rollback | 6.60 | 122 |
| 1,000 | 1,000 | Atomic | 7.59 | 1,250 |
| 1,000 | 1,000 | Batch inside atomic | 9.37 | 1,573 |
| 1,000 | 10 | Atomic | 0.076 | 13 |
| 1,000 | 10 | Abort | 2.29 | 15 |
| 10,000 | 10 | Atomic | 0.104 | 13 |
| 10,000 | 10 | Abort | 35.85 | 15 |

[Rollback rebuilds every index](../../../src/Record/RecordStore.php#L106). Across runs, the last case took 34.8–57.0 ms. Removing a single batch would also remove conflict checks and selection rules unless those move into the store. The direct timings only establish a lower-complexity control.

### How much history to keep

A separate experiment updates one existing non-null integer field on real `Record` instances. The same 10,000 changes are distributed two ways. Times include recording the history and applying changes. Restoration and supported replay are checked afterward. These variants omit store indexes, key changes, missing values, coverage, nested scopes, tracking and cleanup. They are deliberately smaller than a transaction implementation.

| History layout | 10,000 records × 1, ms / KiB | 100 records × 100, ms / KiB |
|---|---:|---:|
| No history | 9.03 / 0.7 | 4.68 / 0.7 |
| Current checkpoint closure per touched record | 13.01 / 11,354 | 5.11 / 114 |
| Original field array per touched record | 9.64 / 3,932 | 5.04 / 40 |
| Original price per touched record | 9.35 / 261 | 4.94 / 3.3 |
| Original and final field arrays | 9.87 / 4,192 | 4.98 / 42 |
| One PHP array per edit with ID, old and new price | 9.01 / 2,370 | 7.04 / 2,370 |
| Same triples in one flat PHP array | 10.20 / 517 | 5.74 / 517 |

Two independent choices matter. **Layout** alone reduced the per-edit peak from 2,370 to 517 KiB. **Coalescing** by touched record makes memory depend on distinct records even with repeated edits. A compact log can beat whole-row snapshots on broad, sparse edits. The fixed-price case has dense integer IDs and needs no field identifier or presence bit. It is an optimistic bound. Retaining final arrays also underestimates long-term redo memory because later writes can force array copies.

The [shared-row benchmark](../../../benchmark/shared_rows.php) provides an end-to-end control. Two runs of the baseline writable fetch took 151.0 and 153.9 ms with a 9,173,072-byte peak, 201 orders, 402 items and five statements. The history measurements cannot predict the change in this number.

### Follow-up experiments on PHP 8.3.13

These temporary prototypes ran outside the repository. The checked-in scripts above measure the baseline. Reproduce comparisons against the production implementation as each step lands.

| Updating 2,000 existing records, median of eight run medians | Simple fields | Shared aliases | 64 additional fields |
|---|---:|---:|---:|
| Original implementation | 10.84 ms | 13.54 ms | 15.18 ms |
| One merge | 10.48 ms | 12.69 ms | 14.85 ms |
| One merge and one alias expansion, mutable | 10.21 ms | 11.79 ms | 14.84 ms |
| Same preparation, immutable state | 10.66 ms | 12.15 ms | 15.45 ms |

The journal mechanism was held constant. The mutable variant already benefited from removing duplicate preparation. Immutable state lets us reinstall the previous state by reference. It introduced an allocation and a field-access cost. A separate prototype retained about 64 extra bytes per managed record. Benchmark the merge and state changes independently.

Cloning a store left both copies pointing to the same changed record. A separately cloned record had the old values but a different identity. Saving every record's fields alongside a cloned store for ten updates in a 10,000-record session used about 1,819 KiB of additional peak heap, versus 13 KiB for the current journal.

For one changed selection among 10,000 contexts on a single record, cloning the weak map took about 983,136 additional bytes. Saving only the affected entry took 792 bytes in that isolated experiment. An in-memory check restored the original image, an explicit null and a modified target's fields, removed a new entry and left another context untouched. These figures exclude full ORM tracking and should not be extrapolated to an entire session.
