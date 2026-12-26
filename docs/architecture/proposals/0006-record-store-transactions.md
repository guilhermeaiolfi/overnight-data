# Proposal 0006 — RecordStore transactions and version history

**Research only, measured on e89de733.** The [current pipeline](../../read-write.md) still publishes a separate read batch. This proposal concerns in-memory changes during a fetch. Database commit, durable recovery and flush retry have different contracts.

## What should be reversible?

A loader enriches a post, selects its latest image, then maps a DTO. A later child constructor fails. Every reference to the post should see its original fields again. No new index entry, selection, coverage claim or DTO attachment from that fetch should survive. During loading, code using the same store sees the changes immediately.

**Start with one undo journal for the store and savepoints for nested operations.** Let a version identify a recoverable state. An offset into an ordered undo log can identify a savepoint while the transaction lives. If callers eventually need a committed revision for cache invalidation, increment it once per successful outer commit that changes state. An offset can be reused after rollback, so never expose it as a durable identifier. Neither a revision number nor a hash restores data on its own.

Consider a post whose caption starts at A. An outer load changes it to B. An inner load changes it to C and then D.

| Capability | What must be retained |
|---|---|
| Abort the whole load | A |
| Also abort the inner load independently | A and B until the inner scope ends |
| Also move forward across the completed outer load | A and D, or save D on the first rewind while it is still current |
| Visit every transition in either direction | All intermediate changes including C, with ordering |

This is why the required **granularity of recovery** determines the history design. The boundary between successful fetches is a plausible unit for optional replay. No current fetch contract requires C. A rewind followed by a different edit would require dropping the redo suffix or retaining branches. Neither policy is needed for failed loads.

## Evidence from other systems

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

Run `php benchmark/record_transactions.php` from the repository root. [The benchmark](../../../benchmark/record_transactions.php) interleaves variants with two warmups and eleven timed samples per variant. Results below use the median of three process medians and largest incremental PHP memory peak on Windows, PHP 8.3.13 CLI. Input setup and verification are excluded. PHP heap peaks are relative to the start of each operation, not process RSS or lifetime allocations. Timings varied between runs. Use these to choose experiments, not as regression thresholds.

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

The [shared-row benchmark](../../../benchmark/shared_rows.php) provides an end-to-end control. Two runs of the current writable fetch took 151.0 and 153.9 ms with a 9,173,072-byte peak, 201 orders, 402 items and five statements. The history measurements cannot predict the change in this number.

## Design to prototype

1. **Enter the store once per structured fetch.** Write canonical logical values directly to live records. Use a short-lived store for detached structured reads. Preserve scalar streaming and the cheap path for plain arrays. A failed detached read can discard its entire store.
2. **Save a before-image on first change per savepoint.** For an outer change A → B and inner change B → C, the inner rollback needs B even if the outer journal already holds A. On inner success the parent's earliest state wins. Preserve undo order across dependencies such as evicting and reinserting the same key. A log offset alone cannot deduplicate writes across nested scopes. Keep first-touch information scoped to each savepoint.
3. **Keep observation separate from mutation.** An unchanged field was still observed. If an old label is A, then loader one supplies A and loader two supplies B in the same fetch, that is a conflict. A journal alone misses the first observation. Record the observed field set per execution, compare canonical PHP aliases before conversion, distinguish null from missing, and never fill an omitted selection from previous session values. Keep identity checks across alternate and composite keys.
4. **Keep query values on the record, scoped by execution or DTO.** Use the schema binding to distinguish two selections of the same relation, including aliases. Ordered membership can reference the existing order-item and product records. Preserve duplicate positions for keyless inputs and expressions. Bind each mapped child before its parent can reorder it. Arrays only need the execution during materialization. An empty selection is different from an expired context. A weak key handles lifetime. An explicit undo entry is still required when its owner survives an abort. Keep contextual entries out of logical field enumeration, indexes, commands and sync.
5. **Complete a load selectively.** A loader can supply unrelated rows or private correlation keys. Successful execution alone cannot confirm them. Track the eligible fields and links on the store by source and owner. Restore ineligible changes before success, including changes to previously managed records. A shared target may be reachable through one link and excluded through another. One whole-record flag cannot decide this. Keep one authority for values. A second tree of field values would reintroduce the problem.
6. **Undo attachments with their records.** The store controls savepoint order. The ORM owns how to reverse a binding, without teaching the Record module about DTO types. Restore both directions of the tracking index and the previous baseline. Release history on outer completion. Caller-owned objects and external side effects cannot themselves be undone.

### Known failure and remaining design risks

With a writable query that returns a post and a caller retaining the mapped DTO, this reproduces a rollback gap on the measured revision.

```php
$dto = null;
try {
    $session->records()->atomic(function () use ($query, &$dto) {
        $dto = $query->fetchOne(1);
        throw new RuntimeException('Abort outer load');
    });
} catch (RuntimeException $error) {
    // Check the store and the surviving DTO after the outer rollback.
}
```

The post collection was empty but `$session->representations->trackedOf($dto)` still returned tracking data. [Session tracking](../../../src/ORM/Persistence/Session.php#L251) ends its [attachment scope](../../../src/ORM/Representation/ProjectionTracker.php#L41) before the outer journal ends. Weak keys alone cannot resolve this. Require an empty collection and no tracking after the abort, and verify that an older attachment survives.

In-place loading also makes partial changes visible through held references and reentrant callbacks. Treat nested operations on that store as part of the same transaction. Confirm the intended behavior for independent work on the same session before relying on this in public callbacks. The store cannot provide a database snapshot across statements or undo a committed database write. Keep the existing ban on flush during an active record operation.

## Next experiments and decision criteria

- Try parallel packed arrays for operation, target and previous state. Assign a distinct generation to each savepoint, including siblings at the same depth. Compare first-touch tracking in the journal with stamping records, accounting for external records shared across stores. On inner rollback restore the parent stamp. On inner success ensure the parent's earlier undo entry remains valid. A generation identifies a logging scope, independent of any committed revision.
- Compare compact first-touch record state with a flat reversible change log inside the real store. Include wide rows, nulls, unchanged reads, alternate keys, repeated enrichment, nested success and failure, external record references, and a high proportion of new identities. Include time to release the journal and memory retained across many queries. Avoid allocating a closure per record on the common path if the measured benefit survives.
- Compare full index rebuild with restoring affected entries. For a unique key exchange, detach all affected current tuples before restoring old ones. Verify original order, lazy indexes, deleted flags and full/partial coverage. A rare full rebuild can still be preferable if maintaining extra metadata penalizes every successful fetch.
- Measure per-node weak maps against a lazily allocated map per record with bindings grouped by owner. Verify that execution copies and DTOs can die, including cyclic graphs. Bound empty nodes when aliases vary across long sessions.
- Require [nested rollback](../../../tests/Record/AtomicRecordStoreTest.php), [different selections on one identity](../../../tests/ORM/Representation/ObservedSelectionTest.php), [constructor reordering](../../../tests/ORM/Persistence/OrderProductsTest.php), [canonical values](../../../tests/ORM/Query/FetchedValuesTest.php) and [unmatched input](../../../tests/Query/LoadRuntimeLifecycleTest.php) to hold. Add the surviving DTO case and a successful overfetch that must leave an existing unrelated record untouched.
- Repeat end-to-end arrays, objects, DTOs and writable reads with the same queries, counts and outputs. Only choose a layout after comparing median, tail latency and peak memory across runs. Revisit persistent redo if a consumer needs to revisit successful commits. Replaying a complete session would also require a lifetime policy for expired DTOs and execution contexts.
