# ORM Persistence

> **Legacy reference.** This page describes the original session and its extensions. For the default session on this branch, see the [V2 runtime](v2.md#public-runtime).

The ORM persistence layer writes scalar record fields and plans configured relation changes. It is intentionally small: representations synchronize into `RecordState` and relation state, `ChangeSet::capture()` snapshots changed state once, `FlushPlanner` runs the single linear planning pipeline (authorize → generate → transform → consolidate → order & validate → seal) over a single `FlushPlan`, and `FlushAttempt` executes neutral commands inside an executor-backed transaction.

It is not a full entity manager, unit of work, automatic relation cascade writer, or public transaction coordinator. Command executors used with `Session::flush()` must implement `TransactionalCommandExecutorInterface`; flush always runs inside that executor-backed transaction and refuses executors that do not provide one.

## Flow

```text
RepresentationSyncer
  object scalar fields -> staged field updates and baseline acknowledgments

RelationEditor (Session::relation())
  explicit attach / detach / replace / set / clear -> ToManyRelationState / ToOneRelationState

ChangeSet (ChangeSet::capture())
  session state + staged field updates -> immutable RecordSnapshot + ToOneRelationChange / ToManyRelationChange

FlushPlanner & RelationPersistencePlannerInterface
  ChangeSet -> authorize logical operations once -> generate independent RowEffects (records + relation planners) into mutable FlushPlan
  -> run operation-level (planOperation) and write-level (transform) behavior hooks & mandatory scopes & optional FlushPlanTransformerInterface
  -> consolidate compatible writes after transformations (preserving distinct ordered writes and provenance), strip no-ops once, order writes, enforce plan integrity invariants, seal FlushPlan

FlushExecutor / FlushAttempt
  resolves ValueRefs, applies PHP generators, executes commands in an outermost transaction, invokes optional beforeCommit, collects ExecutedWrite receipts
  publishes to the session and notifies the optional flush observer after commit

CommandExecutorInterface
  executes neutral commands
```

### Planning Architecture (Outside-In)

Planning starts from the frozen `ChangeSet` produced by synchronization and delivers a sealed, ordered `FlushPlan` to execution without re-reading DTOs, duplicating `ChangeSet` captures, or bouncing between separate batch/compiler/draft layers:

1. **Single interpretation & early authorization:** `FlushPlanner` and `FlushExecutor` derive logical operations (roots, nested creates, relation-only owners, explicit permissions) once from `ChangeSet` and authorize them before side effects or write generation. Whether a change came from a tracked entity mutation, a PATCH array, or a DTO, it produces an equivalent authorized operation. When operation middleware or `beforeFlush()` hooks mutate or admit additional session state, `ChangeSet` is recaptured once before entering `FlushPlanner`.
2. **Independent contributions on a single `FlushPlan`:** `FlushPlan` is mutable while planning and sealed before execution—there is no separate `FlushDraft`. Record changes and `RelationPersistencePlannerInterface` contributions are added with independent write IDs and provenance (`origins`, `fieldOrigins`), folding relation FK updates for `NEW` records onto their `Insert` so behaviors and scopes observe the complete insert payload. A relation-only change (such as an M2M attach/detach) emits zero owner-row SQL unless a behavior explicitly adds one.
3. **Operation-level & write-level hooks with full parity:** Built-in and third-party behaviors participate through the exact same contracts: `planOperation()` observes every logical operation (including M2M-only owners with no own-row write), and `transform()` mutates, replaces (e.g. soft delete turning `Delete` into `Update` with `removesRecord: true` while preserving mandatory scope conditions), or adds independent writes (`$plan->add(...)`).
4. **Consolidation and ordering.** After all transformations finish, a single pass merges compatible unordered contributions on the same target while preserving their origins and mandatory conditions. Writes ordered directly or transitively through `before()` or `after()` keep distinct identities, as do updates following an insert on a new record. If a merged write would allow zero affected rows, its contributions must have identical conditions. Otherwise planning rejects the merge. The planner removes no-ops, resolves value agreements, orders writes with `FlushWriteOrderer` (including generated-key dependencies), and checks deletion conflicts, primary key immutability and key references before sealing `FlushPlan`.

`FlushExecutor` coordinates the four-stage flush lifecycle: Synchronization (`RepresentationSyncer` + single `ChangeSet::capture()`), Planning (`FlushPlanner`), Execution (`FlushAttempt` inside an outermost `TransactionalCommandExecutorInterface` transaction, skipped when the plan is empty and no `beforeCommit` callback exists), and Reconciliation (commit-gated session publication, scalar projection reconciliation, and post-commit hooks/observer, with `SessionCheckpoint` restoration and rollback hooks on pre-commit failure). `Session` owns the in-memory runtime stores used by that flow: weak `RepresentationStateStore`, strong `RecordStateStore`, strong `RelationStateStore` for both to-many and to-one state.

Normal callers use `Session::flush()`. Low-level callers can also construct `FlushExecutor`, inspect `ChangeSet::capture($context)`, or build plans directly with `FlushPlanner::plan($changeSet, $transformer)`. `FlushExecutor` always owns an outermost root transaction via `TransactionalCommandExecutorInterface` and rejects flushes started inside an active transaction (`isInTransaction() === true`). (`PdoConnection::transaction()` supports SQL savepoints for low-level database transactions, while ORM flushes stay outermost-only.)

The necessary write steps (and the matching read steps) are in [`../read-write.md`](../read-write.md). This document is the current how-it-works for change sets, row effects, relation planners, and SQL execution.

## State And Sync

During inbound adoption, identification, writable query hydration, and sync, the session reads scalar and relation paths with `map($object, gateway: $gateway)->shallow()->to([])`. It reuses each visited object's mapped properties within one pass. Arrays, iterables, and nested objects pass through as written, so the session tracks the exact child instances exposed by the mapper. Schema paths refer to the names exposed by the mapper, and a required relation omitted from its output produces a missing-path error. The default object mapper treats properties marked `#[Hidden]` as missing. PATCH updates omit missing fields and apply explicit `null` values.

`new Session($executor, gateway: $gateway)` uses that `ConversionGateway` for representation reads in the session's default components. Sessions without an explicit gateway use `Mapping::getDefaultGateway()` for those reads. Custom mappers that override the default object mapper can be placed first with `$gateway->getMapperManager()->prepend(MyMapper::class)`.

`$runtime->legacySession()` uses the runtime's command executor and the same gateway as `$runtime->query(...)`. Pass a `FlushHistory` to `$runtime->legacySession($history)` to journal writes. `(new SqlRuntimeFactory())->legacy($pdo, $gateway)` shares the supplied gateway across SQL value conversion, query object export, and sessions created by the runtime. `$runtime->getGateway()` returns that instance.

Expose live relation targets through public properties with the default object mapper, or through a custom mapper. The session uses the original PHP instances to resolve their tracked state.

A writable query can hydrate a custom entity through a writer registered on the runtime gateway. Prepend the writer and its matching mapper when they need to take priority over the defaults. The mapper must expose the scalar and relation paths selected by the query so the session can track the entity and flush changes.

`RecordState` is the persistence source of truth. It stores canonical PHP values keyed by collection field name, the original clean snapshot, lifecycle state, and identity through `ON\Data\Key`.

Writable query hydration and `Session::identify()` capture explicit `null` field values in clean snapshots. A field that was omitted stays absent from the snapshot.

Representations are user-facing objects or values. A representation object can drift from its record state until synchronization happens. `RepresentationStateStore` associates the object with `RepresentationState` through weak object keys, so the session does not keep otherwise-unused representation objects alive. `RepresentationSyncer` uses field schemas to stage scalar updates. A representation edit conflicts when its value and the current record value differ from each other and from the representation baseline.

`Session::sync(?object $representation = null, ?RepresentationSchema $schema = null)` synchronizes scalar fields and admits pending write intents. With no argument it first applies all pending update/create intents, then syncs tracked representations and collects existing changed relation states. Flush applies the same pending intents before starting its write transaction. On an already-tracked object without a pending intent/schema, `sync($object)` synchronizes scalar fields only and never walks or mutates relation membership from DTO properties. It returns `SyncResult`, containing scalar sync plans and existing changed relation states. Scalar plans are validated as one batch: differing values targeting the same concrete record field are rejected before any plan is applied. It does not plan relation persistence, flush records, execute commands, mark records clean, or clear relation changes.

For an untracked root object (or staged `create()` / `update()` with replacement schema or flat ops), `RepresentationAdoptionEngine` adopts the root from that schema and follows explicit relation schemas: on `create()`, adopted nested children (new or existing) are linked into relation state; on `update()`, nested children are adopted into the session and only **newly created** children are linked. For `MANY` relation schemas, `null` means no items and a non-null value must be iterable objects. For `ONE` relation schemas, `null` means no target and a non-null value must be an object. Each discovered untracked related object is tracked with that relation schema's `getRelatedSchema()`, and the walk continues recursively while guarding object identity cycles.

Primary-key presence is data, not lifecycle intent. Untracked objects discovered during graph adoption—**roots and related objects alike**—default to `NEW`, even when they contain a complete application-assigned primary key. Missing, complete, and composite primary keys are all accepted for new objects as long as normal insert rules allow them. Use `Session::update($object)` when a real object should be treated as an existing row during adoption; the marker attaches update intent to the PHP object only and does not require a collection, schema, or key at marker time. When that object is later adopted by `sync()` or `flush()`, the schema (or fluent `->identity()`) supplies identity, the record starts from a key-only clean baseline, and present DTO fields are applied as a PATCH (dirty updates). Use `Session::identify($collection, $key)` for key-only existing references with no field writes. Upsert is not implicit and is not implemented here: duplicate application-assigned keys on new objects are planned as inserts and should fail at the database constraint level rather than being silently converted to updates.

`Session::update(object $representation, ?RepresentationSchema $schema = null): IntentBuilder` marks a representation object for update before graph adoption discovers it. Intent is stored in `RepresentationIntentStore` on the PHP object. Fluent `IntentBuilder::identity()` supplies the root key when the PK is not readable from the DTO/map; if both identity and a readable PK disagree, adoption fails. When the object is later adopted as a root or through a relation schema, present fields are written onto the existing `RecordState` (not a silent clean snapshot of the full DTO). See [`session-save-api.md`](./session-save-api.md).

`Session::identify(CollectionInterface $collection, Key|array|int|string $key, ?object $representation = null, ?RepresentationSchema $schema = null): object` explicitly attaches a representation to an existing row known by key (`Key`, key array, or scalar single-field PK) without querying. Without a representation it creates a key-only `stdClass` using same-name primary-key paths. Without a schema it creates a minimal key-only schema. The resulting record is clean, not new or dirty, and can be reused for deletion or explicit relation edits.

For an already-tracked root object, `sync($object)` uses its existing tracked schema for scalar synchronization. Passing an extra schema overlay works with `update($object, $schema)` or `create($object, $schema)` for flat/nested adoption. Query/projection/mixed schemas remain valid provenance for already-tracked or query-created representations because they already have concrete tracked state; they are not used to silently create a new root record.

For a new plain object graph:

```php
$session->create($user, $userSchema);
$session->flush();
```

For an existing plain object that was not loaded through a query or `identify()`:

```php
$session->update($user, $userSchema);
$session->flush();
```

For an already-tracked or loaded object:

```php
$user->name = 'Ada Lovelace';
$session->relation($user, 'posts')->attach($post);
$session->flush();
```

`Session::remove($target)` marks one record for deletion. Passing a `RecordState` tracks it if needed and marks that state removed. Passing an object requires that exact object to already be tracked in `RepresentationStateStore`; `remove()` does not adopt untracked objects and does not accept a schema override. The tracked representation schema must resolve to exactly one concrete root `RecordState`. Projection or mixed schemas that point at multiple records are rejected because they are not safely removable as a single record.

Removal is record deletion only. It does not cascade to related records, perform orphan removal, or infer child deletion from object graph shape. Relation unlinking and membership changes go through `Session::relation($owner, $relation)` (`RelationEditor` backed by `ToManyRelationState` / `ToOneRelationState`, storing `RecordState` members directly) and the configured relation persistence planners. For example, `Session::remove($post)` deletes the represented post row, while `$session->relation($user, 'posts')->detach($post)` unlinks that child from the relation. For many-to-many relations, detaching an identified or scalar-keyed child from an unloaded `ToManyRelationState` deletes the through row without marking the collection fully loaded.

The [relation editing API](session-save-api.md#explicit-relation-edits-sessionrelation) accepts write intent builders from the same session as owners and targets. The editor admits pending intents through the same representation path as DTOs and resolves admitted builders to their tracked record states. A failed admission during editor construction or mutation restores that operation's pending intents and in-memory changes.

`Session::flush()` runs scalar representation sync before relation persistence planning and record flushing. Pre-flush sync never adopts untracked objects off DTO relation properties.

For long-lived workers, prefer one `Session` per request/job. When intentionally reusing a session, call `Session::clear()` between jobs to drop all four runtime stores. If sessions are discarded normally, an extra clear step is unnecessary.

Query hydration seeds relation baselines directly via `mergeBaseline()` with `RelationLoadKnowledge` (`Full` for unqualified loads, `Partial` for filtered/sliced loads, `Unknown` otherwise) on `ToManyRelationState` and `ToOneRelationState`. Inside `RelationEditor`:
- `attach()` / `detach()` work on unloaded, partial, and full to-many states (`detach()` on a `Full` collection rejects targets absent from the baseline);
- `replace()` requires a `Full` to-many collection (or a brand-new owner, which starts with an empty full baseline) and computes exact additions and removals;
- `set()` / `clear()` update `ToOneRelationState`; `HasOne` on an existing owner requires a known baseline before mutation, while `BelongsTo` permits `set()` / `clear()` even when unloaded.

`ChangeSet::capture($context)` snapshots changed and clean `RecordState` instances into immutable `RecordSnapshot` objects and freezes changed `ToManyRelationState` / `ToOneRelationState` entries into `ToManyRelationChange` / `ToOneRelationChange` descriptors before planning runs. Both record planning inside `FlushCompiler` and `RelationPersistencePlanner` implementations remain pure and stateless: instead of mutating `RecordState` or queueing commands directly, they inspect immutable snapshots and yield declarative `RowEffect` objects targeting a tracked `RecordSnapshot` (`RowTarget::record()`), a unique tuple (`RowTarget::unique($collection, $fields, ...$moreFields)`), or an anonymous collection target (`RowTarget::collection($collection)` for transformer inserts). Multi-map `RowTarget::unique()` calls reject literal `null` field values and automatically record overlapping fields as `RowEffect` value agreements; `RowEffect::insert($uniqueTarget)` defaults its insert values to the unique target's fields when omitted.

The built-in relation planners implement `RelationPersistencePlannerInterface` (`validate()` and `plan(RelationInterface, RelationChange): iterable`):

- `ManyToManyPersistencePlanner`: attaches yield `RowEffect::insert(RowTarget::unique($through, $ownerKeys, $targetKeys))->after($owner, $target)` using endpoint `ValueRef`s. Detaches skip `NEW` endpoints and yield `RowEffect::delete(RowTarget::unique($through, $ownerKeys, $targetKeys))->expect(ExpectedAffectedRows::zeroOrOne())->before($owner, $target)` using `RecordSnapshot::getOriginalValue()` on existing endpoints (failing with `StateException` when a non-PK join field is unloaded). Overlapping through columns automatically enforce shared-column equality via `RowTarget::unique()`.
- `HasManyPersistencePlanner`: yields `RowEffect::update()` effects setting owner foreign keys on added children, and either `RowEffect::delete()` (when `exclusive` or child marked removed) or null-FK `RowEffect::update()` guarded by `InverseOwnershipGuard` on unlinks.
- `BelongsToPersistencePlanner`: yields `RowEffect::update()` effects writing target keys onto the owner or clearing nullable inner keys.
- `HasOnePersistencePlanner`: yields unlinks for known previous targets (using `RowEffect::delete()` or nullable `RowEffect::update()`, guarded by `InverseOwnershipGuard`) before linking added targets via `RowEffect::update()->after($baseline)`.

For a single-key `belongsTo`, the owner holds the foreign key in its inner field and the relation's `end()` infers that field's type from the target outer field. A `hasOne` leaves the owner field definition intact and writes the foreign key on the target.

`FlushPlanner` turns a `ChangeSet` into a sealed `FlushPlan`:

- Generates record writes and relation planner writes into a mutable `FlushPlan`, preserving each contribution's identity and provenance (`origins`, `fieldOrigins`).
- Runs operation-level (`planOperation()`) and write-level (`transform()`) behavior hooks, mandatory write scopes, and any optional `FlushPlanTransformerInterface::transform(FlushPlan $plan)`—allowing behaviors to react to relation-only logical operations, rewrite `DELETE` into soft-delete `UPDATE` with `RowEffect::$removesRecord = true` via `RowEffect::toUpdate()`, add timestamps/guards via `withValues()`/`where()`, suppress independent scalar writes, or add extra writes targeting anonymous collections, unique tuples, or the same `RecordSnapshot` with optional `before()`/`after()` constraints.
- Consolidates compatible unordered contributions **after** transformations (merging scalar patches, `NEW` insert `null` placeholders, relation foreign-key writes, and independent compatible behavior writes into one `INSERT` or `UPDATE`, or identical `RowTarget::unique()` tuples) while keeping explicitly ordered or semantically distinct writes on the same row separate with their own identity and order.
- Rejects contradictory writes with both contributing origins (insert vs delete, conflicting field values, non-no-op write against a deleted record, or disjoint `ExpectedAffectedRows`), strips no-op updates once, resolves value agreements, orders writes via `FlushWriteOrderer`, enforces mandatory integrity invariants unconditionally, and seals `FlushPlan` before execution. `RowEffect::$removesRecord` defaults to `$operation === RowEffectOperation::Delete`; when `true` on an applied `Update`, `FlushAttempt` evicts the soft-deleted record from session stores and frees identity-map keys just like a physical delete.
- Enforces `RowTarget::unique()` overlapping-field and `requireSameValue()` shared-column equality at compile time when concrete and defers unresolved `ValueRef` checks into `RowEffect::$valueAgreements` (rebuilding planned value/delete/update maps from the transformed `FlushDraft`).
- Rejects unresolved generated-key `ValueRef` cycles (`StateException`) and explicit `before()`/`after()` cycles (`InvalidCommandException`) while allowing concrete app-assigned mutual `NEW` cycles, then topologically orders the remaining writes into deterministic waves.
- Validates the resulting `FlushPlan` through the rules in `FlushPlanValidator`. The default rules are `DeletionConflictRule` (checking `removesRecord` deletes and updates alike), `ImmutablePrimaryKeyRule`, and `ResolvableKeyReferenceRule`. Pass a custom validator to `FlushCompiler` to use a different rule stack.

## Internal Value References

`ValueRef` is an immutable reference pointing to a `RecordSnapshot` and field name (`ValueRef::field($snapshot, $field)`). It lives strictly inside `RowEffect` instances during flush compilation and attempt resolution — never inside `RecordState` values or concrete `RowCommand` objects (`InsertCommand`, `UpdateCommand`, `DeleteCommand`).

When one write depends on another record's field value (such as a database-generated auto-increment ID or a PHP-generated value from `When::INSERT` / `When::UPDATE`), `FlushCompiler` orders the source write ahead of dependents (for missing, `null`, generated, or updated fields). Inside the transaction, `FlushAttempt` resolves ready `ValueRef`s against its private per-attempt working values right before validating `valueAgreements`, running field generators, and building concrete storage commands. This keeps rolled-back generated values completely isolated from live `RecordState` objects and keeps commands free of symbolic references.

## Commands

Persistence commands are database-neutral, immutable, and strictly concrete (`RowCommand` rejects `ValueRef` instances on construction):

- `InsertCommand`
- `UpdateCommand`
- `DeleteCommand`

Each command carries the owning `CollectionInterface` and canonical values keyed by field name. `UpdateCommand` and `DeleteCommand` also accept query conditions for guarding the write.

Composite identity remains first-class. Update and delete identities are keyed by primary-key field name in definition order (or unique identity fields for `RowTarget::unique()` writes). Clean records do not block a flush, and removed keyless records are discarded without a command. Removed keyed records only require concrete delete identity values.

## Execution

`CommandExecutorInterface` is the adapter boundary:

```php
public function execute(CommandInterface $command): CommandResult;
```

`CommandExecutor` is the adapter-agnostic write boundary. It prepares a separate storage command by converting concrete field values from canonical PHP through `ConversionGateway` (`PhpRepresentation` → `StorageRepresentation`), using the same conversion authority as query literal binding and result mapping.

The built-in `SqlCommandExecutor` runs parameterized insert, update, and delete statements. `SqlCommandCompiler` resolves the physical SQL names.

- The table comes from `CollectionInterface::getTable()` with the connection's table prefix.
- Column names come from the field definitions. An unknown command field raises `InvalidCommandException`.

`SqlCommandExecutor` receives storage values and delegates flush transactions to `ConnectionInterface`.

Database executors must implement `TransactionalCommandExecutorInterface`. `FlushExecutor` rejects plain non-transactional executors with `NonTransactionalFlushException` and active outer transactions (`isInTransaction() === true`) with `PersistenceException`. Adapters that return `null` must guarantee that `transaction()` commits at the root boundary. While a flush is running (including during transformers and `beforeCommit`), the session rejects concurrent flushes and session mutations (`SessionContext::isFlushPending()`).

Both `Session::flush()` and `FlushExecutor::flush()` accept a `beforeCommit` closure (`Closure(FlushResult): void`). It runs inside the transaction, even on empty plans, after the writes and record identity checks. It receives the immutable `FlushResult` with `ExecutedWrite` receipts (resolved canonical PHP identity, values, PHP + DB `generatedValues`, command, `CommandResult`, `removesRecord`, `getKey()`, `wasApplied()`). Throwing from `beforeCommit` rolls back the transaction, skips observer `afterCommit()`, and keeps session edits intact for retry.

After that callback, the session checks the scalar values it can publish from applied writes. It matches the source record and field to each public writable path. A typed property receives the value in its destination type. An initialized readonly property that already holds the correct value needs no assignment. A required assignment that is known to be impossible fails inside the transaction. The session publishes the values and advances the corresponding baselines only after commit. A later edit remains pending against the new baseline. See [scalar values after commit](session-save-api.md#scalar-values-after-commit).

If publication itself fails after commit, `PostCommitPublicationException` exposes the confirmed `FlushResult` through `$result` and chains the original failure. Some projections may still be stale. Reload the affected state before further work. Repeating an insert can duplicate committed data.

The optional `afterCommit` callback receives the same `FlushResult` after publication, before the observer's `afterCommit()`. The database has committed at that point. An exception from a post-commit callback or observer does not undo the write. If `endFlush()` also fails, the first error takes precedence.

## Affected-row validation

`FlushAttempt` validates affected rows via `RowCommand::assertAffectedRows()` after each command executes. Insert, update, and delete commands default to expecting one affected row (`ExpectedAffectedRows::exactly(1)`), and merged `RowEffect`s intersect compatible expectations via `ExpectedAffectedRows::intersect()`.

Many-to-many through-row deletes use `ExpectedAffectedRows::zeroOrOne()` so unlinking an already-absent or concurrently reassigned tuple succeeds without failing or deleting a reassigned row.

When the actual affected-row count does not match the command policy, flush raises `UnexpectedAffectedRowsException` and rolls back. The session retains admitted writes and pending edits for retry.

## Generated Values

`CommandResult` can carry generated values keyed by field name. Inside a transaction, `FlushAttempt` records generated values in its private working state so later dependent writes in the same flush can resolve foreign keys; only after commit does `FlushAttempt::publish()` apply those values, mark records clean, and index complete keys in `RecordStateStore`.

Field definitions declare generation with `->generator($classOrInstance, $arg = null, $when = null)`:

```php
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;

->field('id', 'int')->generator(DatabaseGenerator::class)->end()
// sugar:
->field('id', 'int')->autoIncrement(true)->end()

->field('balance', 'int')
    ->generator(new DatabaseGenerator('user_balance_seq'))
    // or ->generator(DatabaseGenerator::class, 'user_balance_seq')
    // or ->generator(DatabaseGenerator::class, ['sequence' => 'user_balance_seq'])
    ->end()

->field('token', 'string')
    ->generator(UuidGenerator::class, null, When::INSERT)
    ->end()

->field('updatedAt', 'datetime')
    ->generator(NowGenerator::class, 'UTC', When::INSERT | When::UPDATE)
    // or ->generator(new NowGenerator('UTC'), null, When::INSERT | When::UPDATE)
    ->end()
```

- `DatabaseGenerator` — database-owned (identity / sequence / DB default). Optional `$arg` is a sequence name (string) or `['sequence' => '...']` used as schema metadata for the column default (and passed through to `lastInsertId($sequence)` on the non-RETURNING path). Executors fill `CommandResult`:
  - The insert and update readback rules below determine which values are recovered. `CommandExecutor` converts them back to canonical PHP.
- `UuidGenerator` — PHP-owned RFC 4122 UUID v4 string (`xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx`). No constructor arg.
- `NowGenerator` — PHP-owned `DateTimeImmutable('now')`. Optional `$arg` is a timezone name (e.g. `UTC`) or pass `new NowGenerator('UTC')` / `new NowGenerator(new DateTimeZone('UTC'))`.
- `PhpFieldGeneratorInterface` runs before INSERT or UPDATE, according to the `When` bitmask. `GenerationContext` provides the collection, field, current values, original values, and generator argument. `$arg` may be a scalar, a list of constructor args, or a single constructor value.
- Instances are allowed when they implement `GeneratorDefinitionArgInterface` (or you pass an explicit `$arg`); they flatten into the array definition as `class` + `arg`.
- `autoIncrement(true)` is sugar for `generator(DatabaseGenerator::class, null, When::INSERT)`.

`SqlCommandExecutor` requests omitted insert columns, such as SQL defaults and generated keys. An explicit `null` in the insert payload counts as a supplied value. Update readback uses a follow-up `SELECT` for fields tagged `DatabaseGenerator` with `When::UPDATE`, so it can see changes made by triggers.

PostgreSQL, SQLite 3.35+, and MariaDB 10.5+ support `INSERT ... RETURNING`. SQL Server uses `OUTPUT INSERTED`. A returned row counts as one affected row. For SQLite inserts that report zero and return no row, the executor checks `SELECT CHANGES()` on the same connection.

MySQL and older SQLite or MariaDB use a single generated primary key from `lastInsertId($sequence)` and then `SELECT` any remaining values when a complete identity is available. An application-assigned key also works for the follow-up query. SQLite `RETURNING` exposes values from before AFTER triggers. SQL Server `OUTPUT` exposes pre-trigger values and fails on tables with enabled INSERT triggers. Set `insertReturning: false` in `ConnectionConfig` or `PdoConnection` to select the fallback on either engine. Supply a key for SQL Server inserts on this path because the driver's last identity can come from a table written by a trigger.

Generated values use field names as keys. A requested column returned as SQL `NULL` appears with a PHP `null` value. `CommandExecutor` converts storage values before `FlushAttempt` stores them in working state. A successful commit publishes the staged scalar edits, generated values, and baseline updates. A failed transaction discards the attempt and leaves scalar and relation edits pending for retry.

## Small Example

```php
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Record\RecordState;

// Use a PDO connection with the app_users table already created.
/** @var PDO $pdo */

$definitions = new Definitions();
$definitions
    ->collection('users')
    ->table('app_users')
    ->primaryKey('id')
    ->field('id', 'int')->column('user_id')->autoIncrement(true)->end()
    ->field('name', 'string')->column('full_name')->end();

$registry = $definitions->build();
$users = $registry->getCollection('users');

$runtime = (new SqlRuntimeFactory())->legacy($pdo);
$session = $runtime->legacySession();

$record = RecordState::new($users, [
    'name' => 'Ada Lovelace',
]);
$session->getRecords()->add($record);

$session->flush();

$generatedId = $record->getValue('id');
```

The legacy factory wires `CommandExecutor` around `SqlCommandExecutor`.

## Public Runtime

`FlushExecutor` is the orchestration service for a flush cycle. It:

- runs session preparation to admit pending intents, then stages representation scalar updates
- captures an immutable `ChangeSet` (`RecordSnapshot` + `RelationChange` objects)
- compiles row effects from changed record snapshots and configured `RelationPersistencePlannerInterface` planners via `FlushCompiler` (and any optional `FlushPlanTransformerInterface`) into a `FlushPlan`
- runs `FlushAttempt` inside a flush-owned outermost transaction, invokes optional `beforeCommit($result)`, then publishes session state and notifies the configured observer after commit
- returns immutable `FlushResult` with sync plans, `CommandResult`s, and `ExecutedWrite` receipts

`Session` is the small runtime container around tracked representations, records, and relations. It provides public entry points for staging writes, explicitly editing relations via `Session::relation()`, syncing scalar fields via `sync()`, and flushing planned persistence work.

This is deliberately not an `EntityManager`. There is no repository API, object proxy system, lifecycle event system, generated model layer, or relation cascade writer. `sync($object)` is graph synchronization only; it is not a cascade policy, orphan-removal policy, generated-key dependency sorter, or transaction boundary. `remove($object)` only removes an already-tracked representation that maps to one concrete record.

The session admits pending intents as one in-memory batch when you call `sync()` without an object or call `flush()`. If any intent fails admission, every intent in the batch stays pending, and the session restores any state changed during admission. After a successful admission, a persistence or `beforeCommit` failure leaves the admitted writes tracked for retry. A rolled-back transaction discards the attempt's generated values, clean transitions, baseline acknowledgments, and relation diff clearing.

`Session::flush()` always runs inside a database transaction via `TransactionalCommandExecutorInterface` (including `CommandExecutor` wrapping `SqlCommandExecutor`). Executors that omit that interface are rejected with `NonTransactionalFlushException`. There is no separate transaction API on `Session`.

For an optional, bounded journal of committed commands and transactional undo, see [Flush history](./history.md).

## Current Limits

- Scalar insert/update/delete plus configured relation persistence planning only.
- Untracked root objects passed to `sync($object)` need an explicit root `RepresentationSchema` targeting one collection; related objects use each relation schema's `getRelatedSchema()`.
- Untracked objects adopted by `sync()` become new records by default. Mark `Session::update($object)` (with a complete readable primary key through the schema, or `->identity()`) to PATCH present fields onto an existing row, or use `identify()` for key-only existing references with no field writes.
- `identify()` is the public key-only existing-record primitive. It does not query or load records from the database.
- `sync()` accepts object roots only; array input is not supported yet.
- No automatic relation cascade writes.
- No automatic graph adoption from `flush()`.
- `Session::flush()` requires `TransactionalCommandExecutorInterface` and always uses outermost executor-backed transactions; there is no separate transaction API on `Session`.
- Non-transactional flush is not supported (`NonTransactionalFlushException`).
- No optimistic locking or stale-row revision conflict handling beyond representation sync baseline checks.
- No lazy loading.
- No repositories, `EntityManager`, `UnitOfWork`, lifecycle events, proxies, or generated model layer.
- No `Session::refresh()` of an existing row; omitted insert columns and `DatabaseGenerator` update columns are recovered on the write path via `RETURNING` or a follow-up select as documented above.
- No batch command execution.
- No public SQL command API.
- With the default object writer, writable export supports `stdClass` and mutable public-property classes. Readonly classes and classes with readonly public properties require a custom writer and a mapper that exposes the tracked paths.
- Writable iteration is not supported yet.
- Flat projection provenance is for writable query export.
