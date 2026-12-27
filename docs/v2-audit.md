# V2 simplification inventory

Reviewed production callers through `821777c1` on 2026-12-27, starting from V2 at `f064994b`. The [pipeline](read-write.md) defines the behavior. This inventory records which implementations can disappear, what prevents deletion and how to tell when the replacement is complete. Proposed removals are open decisions. Repository searches cannot establish which public methods other applications use.

## What should survive

| Question | Owner | What other code should stop doing |
|---|---|---|
| What does this path mean? | RepresentationSchema | Reconstructing provenance from DTO names, fetch aliases or a second path parser. |
| Which values are visible here? | Record in the given context | Reinterpreting the raw context array in Query and ORM, or widening a sparse selection from the store. |
| Which PHP value or object corresponds to that path? | Mapper | Reflecting properties, interpreting mapping attributes and reproducing PHP assignment rules in Query and ORM. |
| What did this object last show? | TrackedRepresentation | Rebuilding the same field and relation baselines at each entry point. |
| Which objects participate? | Session, with an internal index | Requiring callers to refresh a record context separately after changing a baseline. |
| Which identities and values are confirmed? | RecordStore | Replaying a second tree of logical rows after a writable fetch. Keep pending database results isolated until commit. |

## Proposed deletion order

1. **Complete.** Removed the five unused reader methods and their private path parser. [Reader tests](../tests/ORM/Sync/RepresentationReaderTest.php) now exercise shallow mapping and schema-declared groups.
2. **Choose one writable result contract.** Keep direct loading. Remove the optional tree export, tree import and second mapping callback together. This would retire the ability to exchange a complete logical result, including observations, with a caller outside the store. The [branch table](#read-branches-to-verify-before-removing-the-tree) identifies the remaining users.
3. **Remove the second attachment traversal.** Keep different ways to establish source identity. Once the source is known, use one set of rules for attaching objects and capturing baselines. Include manual loads and post-commit creation in the review. Replacing only the two hydrator methods leaves two more sites.
4. **Finish moving PHP representation knowledge into Mapper.** Share the description of a property between inferred selection, input mapping, shallow reading and in-place refresh. Delete the duplicate reflection cache and coercion logic only when the existing object can be updated without reconstructing it.
5. **Converge the other decisions independently.** Start with key extraction and alias comparison. Keep evidence with different lifetimes separate. The [remaining inventory](#shared-decisions-across-the-rest-of-v2) lists the reasons.

### What keeps the old path alive?

There are two independent reasons for buffering observations. [SelectQuery](../src/Query/SelectQuery.php) requests them for a handler without a store. [LoadRuntime::loadByKey()](../src/Query/Relation/LoadRuntime.php) returns them when called without a read. Removing only the handler leaves the buffer reachable. Removing only `FetchedRow` allocations leaves its static helpers in the ordinary fetch.

| Remove together | Actual dependency to resolve first |
|---|---|
| `FetchedRow`, `exportFetchedRow()`, its recursive `findRelationBranch()`, `bindMapping()`, manual `track()` and the optional fetched-row output parameters | Preserve logical field capture, source resolution and row-local visibility in the normal binding path. The mapper callback already runs before a parent can reorder its children. Keep the original parent and relation association until validation. |
| Observation buffers, `observeRow()`, `observeKeys()`, `getObservations()`, the no-store known-key result and replay through `RecordRead::observe()` | Move the remaining known-key callers to the store result. Continue applying coverage to the store, including an empty slice. Preserve flat source identities and private correlation fields. |
| Repeated interpretation of child selection data | `Record::get()` returns the child record or list. Materialization, the mapping callback and the hydrator each look up the corresponding child context themselves. One traversal must preserve the record, context and parent occurrence together. Sharing a record must remain cheap. |
| Manual synchronization between the tracker and the record | Both hydrator walks, `ProjectionTracker::trackRelation()` and reconciliation pair baseline changes with `refreshRelations()`. The same split exists for sparse schema extension and field refresh. A completed change should update observable selection state once, with one rollback rule for each lifetime. |

**Deletion test for the six original pieces.** Keep `TrackedRepresentation` for the object's baseline. Keep contextual values on `Record`. Narrow `ProjectionTracker` to participation, reverse lookup and savepoint bookkeeping. Remove `FetchedRow` if the transfer contract is retired. `WritableProjectionHydrator` earns its place only for a single attachment algorithm. `RepresentationReader` has no independent reason to remain once Mapper handles PHP access and schema-guided extraction owns field eligibility.

## Who attaches an object?

There are four production sites constructing [TrackedRepresentation](../src/ORM/Representation/TrackedRepresentation.php). The second also serves adoption. Each row describes what the caller actually knows.

| Entry | Evidence and current implementation | Decision |
|---|---|---|
| Writable query | [hydrateFromContext()](../src/ORM/Representation/WritableProjectionHydrator.php) reads execution sources and validates objects using a record/context pair. | Keep pre-constructor association. A shared pair identifies selected data but loses per-parent object ownership. |
| Manual `track()` | [Session::track()](../src/ORM/Persistence/Session.php) resolves supplied logical rows, applies observations and calls `hydrateObject()`. It skips resolution if the root is already a record. | Decide whether to retire manual trees. If retained, translate once at ingestion and use the same attachment checks. Test mixed record and logical child inputs. |
| `adopt()` | The same `hydrateObject()` receives no fetched row. Identities come from the caller. New children may lack keys. | Keep identity-only admission. Never confirm a DTO's display values or claim complete fetched membership. Share baseline construction after identity resolution. |
| `load()` with a DTO | `trackConfirmedProjection()` binds one root, using confirmed values for supplied fields and object values for missing properties. | Preserve the identity of an attached object. Specify whether a supplied difference is an intentional pending edit. Test reloading the same identity with a pending edit and an ignored DTO. |
| Created object after commit | [Reconciler::reconcile()](../src/ORM/Reconciliation/Reconciler.php) attaches the published record and reconciles generated fields. | Keep commit timing and late-edit checks. Share attachment invariants. Failed creates must remain retryable. |

**Proposed removal.** Retire the duplicate recursive walks in the hydrator. Each currently validates source collection and identity, builds field baselines, visits singular and plural relations, records coverage and refreshes contextual membership. Preserve the different evidence above. Moving both walks into one method with a mode switch would leave the same two decisions in place.

## What the external handler does

The handler is the object you pass to `writable($session)`. Query calls it to prepare the fetch and register the mapped objects. [WritableResultHandler](../src/Query/Result/WritableResultHandler.php) defines those calls so Query can work without importing ORM. `Session` is the only implementation under `src/`. Query loads into its record store and calls `attach()`.

An application with its own change tracker could implement this interface itself. For example, its order DTO might display `REF-007` and omit the order ID. Returning `null` from `records()` asks Query to call `track()` with a [FetchedRow](../src/Query/Result/FetchedRow.php) tree containing the DTO, the original `007`, the hidden ID and information about which related rows were loaded.

This custom consumer is separate from a custom relation loader, a mapper, an ordinary detached result and adoption of a caller's object. None of those capabilities requires exporting that tree. Tests implement both handler modes. Manual callers can also construct trees themselves.

**Recommendation pending agreement.** Keep the store-backed Query-to-ORM interface. Retire tree export and manual tree import together unless a consumer needs to transfer a whole fetched graph. `load()` covers a confirmed row. `adopt()` covers identity only. Neither preserves all the evidence in an arbitrary exported tree. Check consumers before claiming equivalence.

### Read branches to verify before removing the tree

| Branch | Current behavior | What should remain |
|---|---|---|
| Plain arrays, detached DTOs, iteration and counts | [SelectQuery](../src/Query/SelectQuery.php) can skip assembly. Iteration rejects writable and structured requests. Count removes object export. | Preserve the cheap path and absence of session effects. |
| Flat managed | [bindFlat()](../src/Query/Relation/RelationOutputProcessor.php) calls `FetchedRow::extractFlat()` and `resolveSources()` even without allocating a tree. | Keep literal aliases and per-row missing versus null. Move field capture to query binding and identity resolution to record ingestion. |
| Structured managed | `processRoot()` consumes raw rows or folded roots. `bindScalars()` uses `capture()`, `resolveSources()` and `observedBindings()`. | Keep source fields, optional joins, expressions, ordered occurrences and distinct link records. Check joined and separate loads, repeated roots and per-occurrence computation. |
| Structured detached | The same processor uses a temporary store. Some projected values enter the computed map directly. Contexts can expire while streaming. | Retain keyless, deferred, hidden and read-only shapes without imposing writable identity requirements. Verify equivalent public output where shapes overlap. |
| External flat and structured | [LoadRuntime](../src/Query/Relation/LoadRuntime.php) uses `fromFlat()` or `exportFetchedRow()`. [SelectQuery](../src/Query/SelectQuery.php) uses `bindMapping()` instead of `bindContextualMapping()`. | If retired, remove the extra mapping callback, exported observations, tree traversal and handler methods. Preserve parent-specific object ownership in the surviving path. |
| Known owner key | [RelationDispatcher::loadInto()](../src/ORM/Relation/RelationDispatcher.php) always supplies a read. `loadByKey()` also supports a no-store result containing target rows and observations. Only tests directly request that alternative in this repository. | Review the second return shape independently. Preserve scope checks, correlation-only owner tuples, additional loader evidence and partial coverage. |

Removal is complete when the remaining paths can execute without any `FetchedRow` helper, tree, or parallel observation export. Preserve [constructor and identity tests](../tests/ORM/Query/FetchedValuesTest.php), [shared memberships](../tests/ORM/Persistence/OrderProductsTest.php), [sparse rows](../tests/Query/Relation/RelationOutputProcessorTest.php) and [nested rollback](../tests/ORM/Representation/ObservedSelectionTest.php). Convert tests that manufacture trees to exercise the surviving capability before deleting the obsolete cases.

## Who understands a PHP object?

The missing mapper capability is updating a particular property of an existing object while preserving its identity. [ObjectWriter::createState()](../src/Mapper/Writer/ObjectWriter.php) clones a supplied `stdClass` or constructs a target. Calling the ordinary writer again cannot safely refresh a tracked instance. The ORM also needs to know whether assignment is possible before executing SQL.

| Responsibility | Evidence | Proposed ownership |
|---|---|---|
| Describe PHP names and directions | [ObjectPropertyMatcher](../src/Mapper/Support/ObjectPropertyMatcher.php) reads `MapFrom`. [MappingNodePropertyFinder](../src/Mapper/Support/MappingNodePropertyFinder.php) reads `MapTo`. [ObjectMapper](../src/Mapper/Mapper/ObjectMapper.php) filters hidden and uninitialized properties. [ClassRepresentationSchemaCompiler](../src/Query/Schema/ClassRepresentationSchemaCompiler.php) independently inspects attributes, promotion and defaults. | Mapper should describe constructor input, object property and exported name together. Query resolves the source against definitions. Schema owns logical paths, provenance and write eligibility. Preserve directional mappings. |
| Read current values | [RepresentationReader::propertiesOf()](../src/ORM/Representation/Sync/RepresentationReader.php) already uses `map(...)->shallow()->to([])` and caches by object. `projectionValues()` walks declared groups. Synchronization, write intents, replacement snapshots and reconciliation use these results. | Mapper should read object and array segments, including custom mappers. Use the schema's segments so a literal dotted alias stays literal. Keep snapshot lifetime in the operation that needs consistent values. |
| Refresh a tracked object | [Reconciler](../src/ORM/Reconciliation/Reconciler.php) walks grouped paths, reflects `MapTo` and `Hidden`, checks mutability and assigns properties. [PropertyAssignment](../src/ORM/Representation/Sync/PropertyAssignment.php) simulates PHP scalar coercion. | Mapper should own property resolution, assignment checks and in-place writes. ORM chooses which confirmed values to apply, preserves later edits and reports failures. A custom constructor or writer does not imply that the object supports in-place writes. |
| Decide what to persist | `rootValues()` and `sourceValues()` select represented sources, writable fields and read-only identity fields. [TrackedRepresentation](../src/ORM/Representation/TrackedRepresentation.php) also resolves unselected writable fields. | Keep persistence policy outside Mapper. Resolve field eligibility with schema and definition metadata. Store what the DTO showed at synchronization separately from confirmed values. |

**Why property names alone are insufficient.** For mirrored attributes the compiler chooses `name` for a regular property and `displayName` for a promoted one. The constructor needs `displayName`. The shallow read returns `name` in both cases. The promoted DTO's baseline contained only `id`. This is a missing distinction between constructor input and the logical field used to read back the object. Changing the query alias alone risks breaking construction.

Verify [inferred DTO selections](../tests/Query/Schema/DtoDrivenQueryProjectionTest.php), [custom writers and readers](../tests/Database/DataRuntimeTest.php), [typed reconciliation](../tests/ORM/Persistence/TypedReconciliationTest.php) and [sparse edits](../tests/ORM/Representation/SparseWriteSemanticsTest.php). Pair each regular property with a promoted equivalent. Include grouped arrays, readonly and non-nullable targets, hidden fields, renamed relations and two views of one identity. Verify the database and the untouched view after commit.

## Shared decisions across the rest of V2

| Decision | Implementations inspected | Disposition and next check |
|---|---|---|
| Logical aliases and keys | [Collection::getKeyFromRecord()](../src/Definition/Collection/Collection.php), [RecordStore](../src/Record/RecordStore.php) and [Attempt](../src/ORM/Planning/Attempt.php) expand aliases. [Synchronizer::indexLocalUniqueKeys()](../src/ORM/Sync/Synchronizer.php) and `FetchedRow::resolveSources()` extract literal tuples first. | Give declared keys one alias-aware interpretation. Keep separate pending and confirmed indexes. Check [publication](../src/ORM/Execution/RecordPublication.php) for alias-only changes to a proposed stable readback key. That last case remains unverified. |
| Loader correlation and record identity | [KeyEncoder](../src/Query/Relation/KeyEncoder.php) equates integer `1` with string `'1'` for driver results. The store distinguishes them. [LoadBranch::extractTuple()](../src/Query/Relation/LoadBranch.php) repeats missing/null/scalar validation over observed fields. | Preserve the two equality contracts. Share validation where semantics agree. Test leading zeros, composite keys, absent components and explicit null before touching indexes. |
| Selection visibility | [RecordRead](../src/Record/RecordRead.php) remembers fields seen for a record during one execution. [Record](../src/Record/Record.php) stores shared state and contextual selections. Flat rows can have different selected fields for the same record. | Keep execution conflict detection, per-occurrence visibility and DTO baselines distinct. No second canonical value cache is needed. Verify sparse rows in both orders with the store already populated. |
| Rollback and publication | [RecordStoreJournal](../src/Record/RecordStoreJournal.php) restores changed records, contexts and indexes. ProjectionTracker participates for object attachments, reverse lookups and baselines. [SyncObservationSnapshot](../src/ORM/Sync/SyncObservationSnapshot.php) captures edits for one flush. | These have different lifetimes. Keep rollback of reads separate from failed flush retry. Retest caught inner failures, outer abort after inner success, late edits and weak references after release. |
| Fetch strategy and result meaning | [FetchMapping](../src/Query/Relation/FetchMapping.php) and [FetchColumns](../src/Query/Relation/FetchColumns.php) assign SQL inputs. [RepresentationSchema](../src/Schema/RepresentationSchema.php) owns public paths. | Keep [ADR 0002](architecture/decisions/0002-fetch-loadbranch-vs-place-schema.md)'s distinction. A flat field may use a joined source without selecting a child. Test aliased projections, repeated destinations and join versus separate loading. |
| Relation behavior | [LoaderResolver](../src/Query/Relation/Loader/LoaderResolver.php) and [RelationMetadataResolver](../src/ORM/Relation/RelationMetadataResolver.php) register built-in defaults. Custom metadata can select a loader and planner. | Registration is distinct from execution. Verify a custom relation can load and write without a new core branch. Preserve owner checks, filtered membership and deferred destinations. |
| Write intent and conflict detection | [WriteIntent](../src/ORM/Write/WriteIntent.php) reads explicit patches, [Synchronizer](../src/ORM/Sync/Synchronizer.php) also discovers DTO edits and new children. Both reach `applyScalar()`. | Keep explicit create/update intent independent of whether an ID exists. Share alias comparison across objects and patches before reducing to one field. Preserve ordered patch overwrite only where the submission contract allows it. |
| Pending commands and generated keys | [Attempt](../src/ORM/Planning/Attempt.php) compares pending creates using unresolved references. [FlushExecutor](../src/ORM/Execution/FlushExecutor.php) orders ready commands and executes additional rounds scheduled by hooks. | The record index cannot identify an ungenerated key. Reuse declared key rules after resolving references. Retain ordering and distinguish two unresolved creates with null IDs. |
| Authorization and behavior guards | [ReadOperation](../src/Operation/ReadOperation.php) expands exposed fields and computed inputs. [SessionAccess](../src/ORM/Persistence/SessionAccess.php) checks parent and child operations. [FieldGenerators](../src/ORM/Behavior/FieldGenerators.php) expands assignments before applying generated values. | Share the definition's alias groups. Preserve per-operation authorization, including when a nested child is also submitted explicitly. Verify renamed and shared fields at each entry point. |
| Conversion and SQL | [SelectExecutor](../src/Database/Query/SelectExecutor.php) decodes selected expressions. [StorageValues](../src/ORM/Execution/StorageValues.php) translates write rows and readback. Both delegate value conversion to [ConversionGateway](../src/Mapper/ConversionGateway.php). | Keep expression aliases separate from physical write columns. Preserve canonical conflict checks before lossy conversion. Exercise renamed fields, overlapping names and generated readback across supported drivers. Only SQLite was probed here. |
| Tags | [QueryTags](../src/Query/Tag/QueryTags.php) delegates normalization and pattern matching to ON Database. It adds logical segment validation, dotted prefixes and immutable transformations. [WhereArguments](../src/ORM/Support/WhereArguments.php) applies the logical rules to query conditions. | The local TagSet was removed. Keep dotted prefix semantics distinct from wildcard matching. Compare selection, condition, scope exclusion and ORM predicates before moving more rules. |

## Completing a migration

For each row, record the surviving decision owner and the callers that stopped making the decision. Search for the behavior as well as the old symbol. A literal key lookup never mentions aliases. Compare normal, sparse, repeated, failed and retry paths through public operations. Keep the before/after diff for the whole migration, separating production, tests and documentation. Close a row with its regression tests, deleted paths and any remaining exception with a concrete reason.

## Appendix — observations to carry into replacement tests

Separate in-memory SQLite probes on PHP 8.3 exposed differences between current paths. Use these scenarios to verify the surviving design. A retired path needs no repair.

| Scenario | Observed result |
|---|---|
| Fetch user 1 as a writable DTO selecting only `name`. Call `load($users, ['id' => 2, 'name' => 'Bia'], $dto)` and flush without edits. | The same object changes identity. User 2 becomes Ada, the name of user 1. Verify rejection before ingestion and retention of the original binding. |
| Use `#[MapFrom('name')]` and `#[MapTo('name')]` on `public string $displayName`. Fetch two views using inferred selections, edit one, update and flush. | A regular property updates SQL and the sibling. A constructor-promoted property updates neither. |
| Two posts share reviewer 2. The second constructor swaps the two reviewer objects between parents. | Managed tracking accepts the swap. Export followed by manual tracking rejects it. Both accept untouched objects. Preserve valid reordering within one collection. |
| Two new children have the same unique `code`. Logical field `alternate` shares that column. | Two `code` values fail before execution. Using `alternate` for either or both reaches two insert hooks and fails in SQLite. All four combinations roll back. |
| Give `getKeyFromRecord()` and manual tracking the same logical input with `number` as an alias for primary key `id`. | The collection resolves the key. Manual tracking reports a missing key. Both accept `id`. |
