# Proposal 0005 — Fetching and loading shared rows

**Implemented.** This document preserves the design and baseline evidence. See the [loader contract](../../../src/Query/Relation/Loader/LoaderInterface.php), [extension guide](../../query/relation-loading.md#custom-loaders) and [read pipeline](../../read-write.md#shared-rows-during-assembly) for the shipped API.

## The rule a loader author should remember

**Call `getRows()` on your own level. If this level supplied no input, it returns rows from the nearest ancestor that did. An explicitly empty result wins.**

A loader may run its own query, add a join to someone else's query, read a file or use several services. Each loader decides how to interpret its share of the input. It submits logical fields to a shared execution store with an explicit destination. The engine schedules descendants.

Changing a relation from joined to separate loading should usually affect only its own `fetch()`. Children keep calling `getRows()` without counting ancestors or registering a forwarding method.

## Walk one selection through the system

```php
$orders->select('id');
$products = $orders->products;
$products->select('name', 'quantity')
    ->orderBy($products->prices->amount->asc());

$products->manufacturer->select('name');
$products->manufacturer->country->select('name');
$products->prices->select('amount')->separate();
```

The representation still exposes `orders.products[]`. Each element represents a product. The public result has no intermediate container. [Proposal 0004](./0004-representation-nodes-and-sources.md) explains how the definitions resolve fields and relations to structural links.

For this example, the proposed runtime can arrange the work as follows. Letters identify datasets in this illustration only.

```text
Orders                      supplies A
└── Order items             supplies B
    └── Product             reads B
        ├── Manufacturer    reads B
        │   └── Country     reads B
        └── Prices          supplies C
```

1. A yields order IDs 1, 2 and 3.
2. B retrieves order items, products, manufacturers and countries for those orders. Each level reads its own fields from B. The price join used to sort products contributes no selected price records.
3. C retrieves all selected prices for the distinct products that survived ordering and pagination. For three items referencing product 10, this query receives only `[10]`. With no products, supply an empty result and issue no price query.

Change only `$products->manufacturer->separate()`. Manufacturer now supplies D, country inherits D, and prices still supplies C. No loader counts ancestor levels. The same rule applies if B came from a catalog file.

The order items level can supply B even when the SQL starts from products and joins order items. Preserve that optimization.

## Public contract to try

```php
interface LoaderInterface
{
    public function fetch(Load $load): ?Closure;

    public function load(Load $load): void;
}
```

- `fetch()` participates in preparation. It may arrange a join, supply rows directly, or return work that needs parent records. A returned closure receives the same `Load` and may return another closure. A terminal return ends fetching for that level.
- `load()` runs once per ready input batch, including an empty batch. The loader controls iteration, grouping and transformation. Six joined rows can describe three order items and one product. Repeated input must be safe.
- `Load` identifies one structural level in one execution. Reuse or evolve the existing branch machinery. Keep the reusable representation free of execution state and avoid a second parser-node hierarchy.

| Author need | Proposed operation |
|---|---|
| Navigate the structure | `$load->parent`, `getCollection()`, `getRelation()` |
| Supply local input or read effective input | `setRows(iterable $rows)`, `getRows(): iterable` |
| Exchange arbitrary information | `save($key, $value)`, `has($key)`, `get($key)` on an explicit level |
| Contribute logical fields | `$load->store->put($fields)` |
| Get distinct owner references in declared key order | `$load->store->references()` |

Use the actual oriented definition link for `getRelation()`, with `null` at the root. Keep the originating selection, aliases, constraints and requested strategy available separately. A private link can have no corresponding public `RelationRef`. Confirm the accessor types with a private link and a dynamic destination before freezing them.

Only rows inherit. A level's saved values stay local. For example, a file loader can call `$load->save(Catalog::class, $catalog)` and a child can retrieve it with `$load->parent->get(Catalog::class)`. Use closure capture for state needed by the same loader later. Keep record data, associations, scheduling and coverage out of this arbitrary state. Clear it after the execution, including on failure.

### A joined loader and a separate loader

The following sketches use an SQL helper supplied for this read. `map()` registers a query's results for a level so descendants can extend it. `join()` contributes a join to the parent's statement and registers that join's columns for this level. `extract()` reads the mapped fields, including hidden keys, from the shared row. The names of these helpers remain open.

```php
// Joined manufacturer, then country, each running its own fetch().
public function fetch(Load $load): ?Closure
{
    $load->sql->join($load);
    return null;
}
```

```php
// Separate prices. This example has a single productId key.
public function fetch(Load $load): ?Closure
{
    $query = $load->sql->query($load->getCollection());
    $load->sql->map($query, $load);

    return function (Load $load) use ($query): void {
        $ids = $load->store->references();
        if ($ids === []) {
            $load->setRows([]);
            return;
        }

        $query->where(x()->in($query->productId, $ids));
        $load->setRows($load->sql->rows($query));
    };
}
```

Both can inherit the same implementation of `load()`.

```php
public function load(Load $load): void
{
    foreach ($load->getRows() as $row) {
        $load->sql->put($load, $row);
    }
}
```

A missing optional join yields no child. An omitted required input is an error. The SQL helper must distinguish these cases and keep hidden dependencies out of public output. A custom loader may instead extract its own portion of a service response or combine `getRows()` with explicitly shared information. The store only accepts declared logical fields in canonical PHP values.

The runtime or an injected collaborator creates queries with the current executor, conversion, services, policies and nested scope context. Keep query creation off `Load`. A parent can have no query. A child can use separate retrieval in that case. An explicit unsupported join must fail clearly. Retain loader control over strategy, SQL joins, correlated queries and record navigation. Keep SQL capabilities optional.

## Scheduling and input lifetime

1. **Resolve.** Build the execution levels from [resolved links](../../../src/Definition/Relation/RelationPath.php). Use their input, identity and correlation fields, including hidden dependencies. An alias has its own execution level. A flat field alone does not schedule a nested loader. Never split a literal field alias on dots.
2. **Prepare top down.** Invoke every participating loader's `fetch()` before executing the query it can extend. An independent loader makes its query available to descendants. A joining loader binds its own source relative to the parent's actual join. Finalize column mappings after all contributors have participated. A join used solely for sorting or filtering has no receiving level.
3. **Run parent first.** Once owner values exist, run the level's returned closure. Replace it with any closure it returns. A pass may stage identities and link keys, then use them to enrich the same records on the next pass. Only the final input is offered to `load()`. Validate required inputs after enrichment. Descendants wait until their parent's loading is finished. Detect a stalled continuation and identify the level in the error.
4. **Share rows within a batch.** Every joined consumer reads the same replayable input and applies its own mapping. Buffer a one-shot iterable once, preserving row order even if generator keys repeat. Release the buffer after its last consumer. An unrelated separate branch should not extend its lifetime. Do not retain one copy per level. Keep ordered associations and deduplicated references across chunks.
5. **Finish and publish.** A normal return from `load()` finishes that batch. After all batches, assemble the public result and map objects. For writable reads, publish validated values and bind tracked objects atomically. An exception at any stage discards staged changes and execution-local state.

### Empty, missing and unfinished inputs

| Situation | Required behavior |
|---|---|
| A level supplied rows | Read them, including an empty array or exhausted empty result |
| A level supplied no local input | Walk to the nearest ancestor with input, regardless of depth |
| Neither the level nor its ancestors supplied input | A call to `getRows()` fails with the level identified |
| A separate query has no owner references | Supply `[]` for that batch and issue no query |
| A separate query was planned but its producer failed to finish | Reject the unfinished read before an ancestor's data can be interpreted as local rows |

**Guard against accidental inheritance.** A prices loader returning early without supplying rows could mistakenly read product rows. A returned callback or a separately mapped statement requires local input. It must resolve that input before loading, even for zero matches. An inherited join requires no extra declaration. A custom file or service loader that intends to supply an empty local result must call `setRows([])`. Without any signal of intent, omission means inheritance. Test both cases. Never reuse the previous batch's rows.

Sharing input does not authorize one loader to skip another. Always let the child participate. It can avoid redundant I/O when it knows its requirements are satisfied. An ID alone cannot establish that all selected fields arrived, and a few cached children cannot establish that an owner's list is complete.

For row-dependent destinations, collect the discriminator and reference fields first. Resolve and group by destination and key pairing, prepare each group's newly known subtree, then run the same lifecycle. Equal IDs in different collections stay distinct. Reapply destination policies, fail on invalid explicit fields and retain read-only deferred projections.

## What the store must guarantee

- **One identity, several appearances.** Merge compatible fragments by collection and declared key using [ReadBatch](../../../src/Record/ReadBatch.php) semantics. Preserve missing versus explicit null. Check aliases in canonical PHP before collapse. Reject disagreement across passes, aliases or repeated SQL rows. A partial row needs a reliable key for enrichment.
- **Ordered results per owner and level.** Correlate through the actual oriented links. Validate owner and target agreement before attachment. Reject unknown fields, ambiguous identities, foreign execution handles and conflicting to-one results. Only reachable observations can affect the session. For a custom association without usable key pairing, prove an explicit owner binding before settling the store API.
- **Exact order items.** Keep the ordered item references, represented product identity and item expressions separately. Collapse SQL copies of a keyed item using its complete key. Preserve two different slots for the same product. Keep the current distinct-target semantics for unkeyed links and reject ambiguous writes. Quantity is read-only unless its exposure explicitly permits writes.
- **Completion and coverage answer different questions.** A successful `load()` needs no `complete()` call. [RelationLoadKnowledge](../../../src/Schema/RelationLoadKnowledge.php) records what is known for each owner, including empty lists. Preserve the `MatchesByKey` coverage default and per-owner overrides. Filters, pages and restricted scopes cap coverage at `Partial`. Undeclared custom results remain `Unknown`. A `Full` empty result can clear stale links. A page of two products out of ten must never authorize removing the other eight. A complete custom relation need not cover the underlying collection.
- **Backend independence.** Keep record merging distinct from result ordering and object baselines. Never confirm a DTO constructor's transformed value. Keep expressions out of canonical records. Preserve [read and write boundaries](../../read-write.md), including unconfirmed keys used solely for correlation.

## Evidence and limits

- Local `master` at `a17dcec8` separated query preparation, node registration and later work. Cycle ORM 2.15.0 separates query-only joins from loaded relations and continues to visit descendants of joined loaders. Keep that composition. Use resolved links and logical field mappings in place of positional parser conventions.
- With the current SQLite engine, the example above used three statements. Separating manufacturer used four with country still joined to manufacturer. Two price rows multiplied three order items into six input rows. Product 10 still needed one prices lookup.
- Disposable experiments tested structural correlation, an ID-first file parent with an SQL child, chained callbacks, and per-row loader dispatch. The dispatch experiment used the existing M2M loader and an adapter. The [lifecycle tests](../../../tests/Query/LoadRuntimeLifecycleTest.php) now exercise the pull-based `load(Load $load)`. A separate in-memory check verified nearest-ancestor lookup, replay, sibling isolation, explicit emptiness and missing input.
- Two existing failures motivate the first step. [LoadBranch](../../../src/Query/Relation/LoadBranch.php) can ignore a name supplied after an ID. An unchecked custom attachment let a quantity edit made through order 1 update order 2's item. Both baseline failures now have [regression coverage](../../../tests/ORM/Query/OccurrenceLoaderTest.php).

### Implementation measurements

The [SQLite benchmark](../../../benchmark/shared_rows.php) reads 201 orders and 402 keyed items sharing one product. It joins the manufacturer and fetches prices separately. Both versions prepared five statements per read. The same vendor tree and PHP 8.3.13 ran both versions, with the archived `src` directory from `ed895f73` supplied as the optional first argument for the baseline. Each run warms up three times and times 21 fetches with fresh sessions. The table reports the median of three run medians and the largest increase in PHP peak memory during a measured fetch.

| Result | Baseline ms | Shared rows ms | Baseline peak bytes | Shared rows peak bytes |
|---|---:|---:|---:|---:|
| Array | 18.474 | 21.113 | 1,789,912 | 1,867,064 |
| stdClass | 48.292 | 51.362 | 1,874,872 | 1,950,424 |
| Typed DTO | 55.009 | 57.698 | 1,292,080 | 1,336,216 |
| Writable typed DTO | 134.723 | 137.896 | 9,021,912 | 9,173,080 |

### Follow-up measurements

A second comparison used the same protocol and rotated the execution order of `ed895f73` (original), `08e02c03` (first implementation) and `2c8772e5` (revised loaders). Compare within this run because timings vary between runs. All three versions prepared five statements per read.

| Result | Original ms | First ms | Revised ms | Original peak bytes | First peak bytes | Revised peak bytes |
|---|---:|---:|---:|---:|---:|---:|
| Array | 18.662 | 22.301 | 17.573 | 1,789,912 | 1,867,064 | 1,328,536 |
| stdClass | 49.537 | 54.716 | 48.586 | 1,874,872 | 1,950,424 | 1,950,136 |
| Typed DTO | 55.850 | 60.729 | 56.743 | 1,292,080 | 1,336,216 | 1,335,928 |
| Writable typed DTO | 145.487 | 150.397 | 151.311 | 9,021,912 | 9,173,080 | 9,173,200 |

The revised implementation caches primary key names on built collections and tracks parents already matched to repeated targets. For adjacent occurrences of the same product it reuses read-only child arrays without computed fields, dynamic targets or further descendants. The array workload used 21% less time and 29% less peak memory than the first implementation. This fixture favors reuse. It cannot predict the gain for distinct products.

Writable reads still build individual tracking data for each placement. The revised writable run medians spanned 140.145 to 151.788 ms, so the 0.6% difference from the first implementation does not establish a speedup or a slowdown. The [one-shot input test](../../../tests/Query/LoadRuntimeLifecycleTest.php) checks release between batches separately. SQL chunking limits the input buffer. The execution still retains the records and ordered associations needed for the full result.

## Implementation sequence and acceptance tests

Keep each step independently reviewable. Add the named tests to the repository so the proof survives without local experiment files. Review the diff, run `composer check` and commit each green step locally.

### 1. Establish the receiving boundary

Start with [LoadBranch](../../../src/Query/Relation/LoadBranch.php), [ReadBatch](../../../src/Record/ReadBatch.php) and [occurrence tests](../../../tests/ORM/Query/OccurrenceLoaderTest.php). Put identity merging and link checks behind one ingestion path shared by built-in and custom loaders. Close direct attachment paths that can bypass validation.

**Pass when** ID then name yields one complete record, conflicting names fail, and a wrong owner or product is rejected even when both identities are in the batch. A failed read leaves the session unchanged. Cover renamed keys, shared columns and a second to-one target.

### 2. Prove the lifecycle on simple links

Exercise the two methods in [lifecycle tests](../../../tests/Query/LoadRuntimeLifecycleTest.php). Evolve [LoadRuntime](../../../src/Query/Relation/LoadRuntime.php) and [FetchMapping](../../../src/Query/Relation/FetchMapping.php) together. Preserve loader-owned joining, correlation and navigation. Review a minimal SQL loader and a file loader before finalizing public signatures.

**Pass when** a child can extend a parent query before execution, two callbacks can enrich records before children run, and a file parent can feed an SQL child. Test every input case above, three inherited levels, a closer separate ancestor, two sibling aliases, a throwing generator and a stalled callback. Repeated fetches must share no state.

### 3. Lower complex relations into structural levels

Give order items and products their own levels. Preserve coordinated query construction across links. Apply owner restrictions, target visibility, sorting and per-owner ranking to the correct query before slicing. Use the existing [M2M loader](../../../src/Query/Relation/Loader/M2MLoader.php) as a behavior reference. Decide how much of its SQL planning remains specialized after proving parity.

**Pass when** [order tests](../../../tests/ORM/Persistence/OrderProductsTest.php) cover order 1 with product 10 in slots 1 and 2, quantities 2 and 5, order 2 with quantity 8 and order 3 empty. With name alone counts are 2, 1, 0. Adding quantity changes no counts. Offset 1 and limit 1 select quantity 5 for order 1, even with two price rows. Verify the three- and four-query traces, private and renamed links, independent aliases, flat and nested manufacturer fields, item expressions and unkeyed cases.

### 4. Exercise the remaining execution paths

Cover [deferred targets](../../../tests/Query/MorphToTest.php), [fetch isolation](../../../tests/Query/SelectQueryFetchIsolationTest.php) and [custom navigation](../../../tests/ORM/Relation/SessionRelationMetadataTest.php).

**Pass when** dynamic groups respect their own fields and scopes, query-only joins never populate selected lists, and flat fields introduce no extra retrieval. Verify explicit unsupported strategies, hidden field promotion, composite keys, related `EXISTS`, loading from a known key without confirming the owner, and `fetchOne()` with a joined collection. Test partial custom inputs and empty owners independently.

### 5. Consolidate publication and review the public API

Trace execution values through [FetchedRow](../../../src/Query/Result/FetchedRow.php) and [Session](../../../src/ORM/Persistence/Session.php). Remove redundant ingestion, collector or observation paths only after their responsibilities are covered. Preserve the public session API. Update the extension guide, pipeline documentation and upgrade notes when the API changes.

**Pass when** repeated products share product edits, exact quantity changes and detach affect one item, and reconciliation and rollback work across projections. A mapped `'REF-007'` keeps the confirmed value `'007'` and causes no update on an unchanged flush. Exercise failed mapping and attachment. Compare query counts, median latency and peak memory with baseline for arrays, DTOs and writable reads. Use more than 100 owners and a shared one-shot input. Verify buffer release and the existing cheap paths for plain selects and streaming.

Review real loader examples before freezing names. The open decisions are how to bind a custom owner, expose strategy and selection information, bound replay memory for high fan-out, and retain optimized SQL without leaking relation-specific decisions into shared code.
