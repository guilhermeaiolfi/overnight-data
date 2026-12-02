# ORM Persistence

The current ORM persistence layer writes scalar record fields and plans configured relation changes. It is intentionally small: representations synchronize into `RecordState` and relation state, dirty/new/removed records become neutral commands, configured relation planners can mutate scalar record state or add commands, and an adapter executes those commands against a backend.

It is not a full entity manager, unit of work, automatic relation cascade writer, or public transaction coordinator. Command executors used with `Session::flush()` must implement `TransactionalCommandExecutorInterface`; flush always runs inside that executor-backed transaction and refuses executors that do not provide one.

## Flow

```text
ScalarRepresentationSynchronizer
  object scalar fields -> RecordState scalar values

RelationEditor (Session::relation())
  explicit attach / detach / replace / set / clear -> ToManyRelationState / ToOneRelationState (RecordState deltas)

RelationPersistencePlanner
  ToManyRelationState / ToOneRelationState changes -> RecordState mutations and/or extra persistence commands

FlushScheduler
  RecordState lifecycle/dirty state -> InsertCommand / UpdateCommand / DeleteCommand

CommandExecutorInterface
  executes neutral commands
```

`FlushExecutor` coordinates the pipeline as scalar representation sync, relation persistence planning, then record flushing. `Session` owns the in-memory runtime stores used by that flow: weak `RepresentationStateStore`, strong `RecordStateStore`, strong `RelationStateStore` for both to-many and to-one state.

Normal callers use `Session::flush()`. `FlushScheduler::run()` is the lower-level command scheduler: it plans record commands, resolves dependencies, executes commands, and finalizes record state. It does not synchronize representations, plan relation changes, or open a transaction. `run(..., deferFinalizers: true)` returns a `DeferredFlushResult` so `FlushExecutor` can finalize record state only after commit.

The necessary write steps (and the matching read steps) are in [`../read-write.md`](../read-write.md). This document is the current how-it-works for scalar commands, relation planners, and SQL execution.

## State And Sync

During inbound adoption, identification, writable query hydration, and sync, the session reads scalar and relation paths with `map($object, gateway: $gateway)->shallow()->to([])`. It reuses each visited object's mapped properties within one pass. Arrays, iterables, and nested objects pass through as written, so the session tracks the exact child instances exposed by the mapper. Schema paths refer to the names exposed by the mapper, and a required relation omitted from its output produces a missing-path error. The default object mapper treats properties marked `#[Hidden]` as missing. PATCH updates omit missing fields and apply explicit `null` values.

`new Session($executor, gateway: $gateway)` uses that `ConversionGateway` for representation reads in the session's default components. Sessions without an explicit gateway use `Mapping::getDefaultGateway()` for those reads. Custom mappers that override the default object mapper can be placed first with `$gateway->getMapperManager()->prepend(MyMapper::class)`.

`$runtime->session()` uses the runtime's command executor and the same gateway as `$runtime->query(...)`. Pass a `FlushHistory` to `$runtime->session($history)` to journal writes. `SqlRuntimeFactory::create($pdo, $gateway)` and `connect($config, $gateway)` share the supplied gateway across SQL value conversion, query object export, and sessions created by the runtime. `$runtime->getGateway()` returns that instance.

Expose live relation targets through public properties with the default object mapper, or through a custom mapper. The session uses the original PHP instances to resolve their tracked state.

A writable query can hydrate a custom entity through a writer registered on the runtime gateway. Prepend the writer and its matching mapper when they need to take priority over the defaults. The mapper must expose the scalar and relation paths selected by the query so the session can track the entity and flush changes.

`RecordState` is the persistence source of truth. It stores canonical PHP values keyed by collection field name, the original clean snapshot, lifecycle state, and identity through `ON\Data\Key`.

Writable query hydration and `Session::identify()` capture explicit `null` field values in clean snapshots. A field that was omitted stays absent from the snapshot.

Representations are user-facing objects or values. A representation object can drift from its record state until synchronization happens. `RepresentationStateStore` associates the object with `RepresentationState` through weak object keys, so the session does not keep otherwise-unused representation objects alive. `ScalarRepresentationSynchronizer` reads field schemas only and applies planned representation field updates into `RecordState` while preserving the conflict rules from the ORM foundation: a representation edit conflicts when its value and the current record value differ from each other and from the representation baseline.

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

`Session::flush()` runs scalar representation sync before relation persistence planning and record flushing. Pre-flush sync never adopts untracked objects off DTO relation properties.

For long-lived workers, prefer one `Session` per request/job. When intentionally reusing a session, call `Session::clear()` between jobs to drop all four runtime stores. If sessions are discarded normally, an extra clear step is unnecessary.

Query hydration seeds relation baselines directly via `mergeBaseline()` with `RelationLoadKnowledge` (`Full` for unqualified loads, `Partial` for filtered/sliced loads, `Unknown` otherwise) on `ToManyRelationState` and `ToOneRelationState`. Inside `RelationEditor`:
- `attach()` / `detach()` work on unloaded, partial, and full to-many states (`detach()` on a `Full` collection rejects targets absent from the baseline);
- `replace()` requires a `Full` to-many collection (or a brand-new owner, which starts with an empty full baseline) and computes exact additions and removals;
- `set()` / `clear()` update `ToOneRelationState`; `HasOne` on an existing owner requires a known baseline before mutation, while `BelongsTo` permits `set()` / `clear()` even when unloaded.

`RelationPersistencePlanner` consumes changed `ToManyRelationState` and `ToOneRelationState` instances. It creates one `RelationEffects` per flush and exposes it to planners through `PersistenceContext::getEffects()`. Planners declare field writes, record removals, standalone commands, and required ordering there. `CommandPlanner` produces commands for managed records after their changes are applied. Many-to-many planners add commands directly for through rows, which have no managed record in the session. During scheduling, a planner's `onCommand()` hook can add write-time conditions to managed record commands.

After scalar synchronization, `PersistencePlanValidator` checks the combined relation effects before applying them to managed records. It rejects cross-owner or cross-relation conflicting field writes, delete-vs-write conflicts (including `InsertCommand` references to deleted records), primary-key mutations on existing records, missing non-PK join key fields on existing records, and unresolved generated-key or `requireRecordOrder()` dependency cycles. A failed flush restores the pre-flush state, including staged relation edits, so the caller can correct them and retry.

`PersistencePlanValidator::defaultRules()` returns the built-in rules in execution order. To customize the stack, pass a list of `PersistencePlanRuleInterface` instances to `PersistencePlanValidator` and inject that validator into `RelationPersistencePlanner`. Each rule inspects the same proposed effects and record store, and the first failure stops validation.

The built-in relation planners are:

- `ManyToManyPersistencePlanner`: consumes `ToManyRelationState` changes for `M2MRelation`, inserting or deleting rows in the through collection.
- `HasManyPersistencePlanner`: consumes `ToManyRelationState` changes for `HasManyRelation`, buffering owner key propagation into added child records and either marking removed children for deletion (when exclusive) or buffering `null` outer-key writes for nullable removals (skipping the null write when the child is already marked removed).
- `BelongsToPersistencePlanner`: consumes `ToOneRelationState` changes for `BelongsToRelation`, buffering target key propagation into the owner record or `null` owner inner keys for nullable clears.
- `HasOnePersistencePlanner`: consumes `ToOneRelationState` changes for `HasOneRelation`, buffering owner key propagation into the current target record and, when replacing or clearing, either marking the previous target for deletion (when exclusive) or buffering `null` outer-key writes when the relation is nullable (skipping the null write when already removed).

For a single-key `belongsTo`, the owner holds the foreign key in its inner field and the relation's `end()` infers that field's type from the target outer field. A `hasOne` leaves the owner field definition intact and writes the foreign key on the target.

For scalar foreign-key relation shapes, the has-many, belongs-to, and has-one planners may buffer a `ValueRef` when the source key is not concrete yet. As `RelationEffects::applyRecordChanges()` applies validated writes, `RecordState::setValues()` collapses any reference whose source key is already concrete. Relation planners resolve the managed `RecordState` records stored directly in `ToManyRelationState` and `ToOneRelationState` (`TrackedRecordResolver`); they do not adopt new objects, load missing relations, or orchestrate transactions.

## Internal Value References

`ValueRef` is an internal ORM state value used to represent a temporary dependency on another `RecordState` field. A `RecordState` may temporarily hold a `ValueRef` in its current values and dirty values. When the referenced field later contains a concrete non-null value, `RecordState::resolveValueRefs()` collapses the reference into that concrete value.

Neutral ORM persistence commands may also temporarily carry `ValueRef` values while they remain inside the flush pipeline. `CommandPlanner` and relation planners can build `InsertCommand`, `UpdateCommand`, and `DeleteCommand` instances that still contain unresolved references. The ORM resolves ready references in place before converting command values for the storage adapter.

`FlushScheduler` flushes records in waves. Before each planning attempt it resolves any now-ready references and only plans records whose command-relevant values are concrete. This allows generated-key dependencies such as a new user with a new has-many post, a new belongs-to target with a new owner, or a new has-one owner with a new target to flush as parent/source insert first, generated value merge second, dependent record command third.

Many-to-many through-row commands use `ValueRef` for mapped owner and target key fields. Within each scheduling wave, ready record writes execute before extra relation commands. Generated owner and target keys can therefore be merged into their records before `CommandValueResolver` resolves a through-row command for `CommandExecutorInterface`.

## Commands

Persistence commands are database-neutral:

- `InsertCommand`
- `UpdateCommand`
- `DeleteCommand`

Each command carries the owning `CollectionInterface` plus canonical field-keyed values. Commands do not carry physical table names, column names, SQL strings, database connections, repositories, or registry lookups.

`CommandPlanner` is stateless. It plans:

- new records as `InsertCommand`
- dirty records with a key as `UpdateCommand`
- removed records with a key as `DeleteCommand`
- clean records as no command

Composite identity remains first-class. Update and delete identities are keyed by primary-key field name in definition order.

`FlushScheduler` preserves command result order by actual execution wave. Clean records do not block a flush, and removed keyless records are discarded without a command. Removed keyed records only require concrete delete identity values; unresolved non-identity values do not block deletion.

## Execution

`CommandExecutorInterface` is the adapter boundary:

```php
public function execute(CommandInterface $command): CommandResult;
```

`CommandExecutor` is the adapter-agnostic write boundary. It prepares a separate storage command by converting field values from canonical PHP through `ConversionGateway` (`PhpRepresentation` → `StorageRepresentation`), using the same conversion authority as query literal binding and result mapping.

The built-in `SqlCommandExecutor` runs parameterized insert, update, and delete statements. `SqlCommandCompiler` resolves the physical SQL names.

- The table comes from `CollectionInterface::getTable()` with the connection's table prefix.
- Column names come from the field definitions. An unknown command field raises `InvalidCommandException`.

`CommandExecutor` calls `CommandValueResolver::assertReady()` before conversion. Ready references are resolved on the original command, and unresolved references raise `InvalidCommandException` before any command is sent to the backend. `SqlCommandExecutor` receives storage values and delegates flush transactions to `ConnectionInterface`.

Database executors must implement `TransactionalCommandExecutorInterface`. `FlushExecutor` runs the whole command wave inside one executor transaction and throws `NonTransactionalFlushException` when the executor does not implement that interface.

## Affected-row validation

`FlushScheduler` validates affected rows after each command executes. Insert, update, and delete commands default to expecting exactly one affected row. Commands can carry an explicit `ExpectedAffectedRows` policy when a different result is valid.

Many-to-many through-row deletes may use a zero-or-one affected-row policy because unlinking an already-absent through row is valid.

When the actual affected-row count does not match the command policy, flush raises `UnexpectedAffectedRowsException`. Failed commands leave record state unchanged for that operation.

## Generated Values

`CommandResult` can carry generated values keyed by field name. `FlushScheduler` merges those values into the inserted `RecordState`, marks the record clean, and indexes it by `ON\Data\Key` when the key becomes complete.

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
- `PhpFieldGeneratorInterface` — PHP-owned; `CommandPlanner` runs `generate()` above adapters before INSERT/UPDATE (`When` bitmask). `$arg` may be a scalar, a list of constructor args, or a single constructor value.
- Instances are allowed when they implement `GeneratorDefinitionArgInterface` (or you pass an explicit `$arg`); they flatten into the array definition as `class` + `arg`.
- `autoIncrement(true)` is sugar for `generator(DatabaseGenerator::class, null, When::INSERT)`.

`SqlCommandExecutor` requests omitted insert columns, such as SQL defaults and generated keys. An explicit `null` in the insert payload counts as a supplied value. Update readback uses a follow-up `SELECT` for fields tagged `DatabaseGenerator` with `When::UPDATE`, so it can see changes made by triggers.

PostgreSQL, SQLite 3.35+, and MariaDB 10.5+ support `INSERT ... RETURNING`. SQL Server uses `OUTPUT INSERTED`. A returned row counts as one affected row. For SQLite inserts that report zero and return no row, the executor checks `SELECT CHANGES()` on the same connection.

MySQL and older SQLite or MariaDB use a single generated primary key from `lastInsertId($sequence)` and then `SELECT` any remaining values when a complete identity is available. An application-assigned key also works for the follow-up query. SQLite `RETURNING` exposes values from before AFTER triggers. SQL Server `OUTPUT` exposes pre-trigger values and fails on tables with enabled INSERT triggers. Set `insertReturning: false` in `ConnectionConfig` or `PdoConnection` to select the fallback on either engine. Supply a key for SQL Server inserts on this path because the driver's last identity can come from a table written by a trigger.

Generated values use field names as keys. A requested column returned as SQL `NULL` appears with a PHP `null` value. `CommandExecutor` converts storage values before `FlushScheduler` merges them into `RecordState`.

Generated values are merged into in-memory record state as soon as the insert command succeeds so later dependent commands in the same flush can resolve concrete foreign-key values. When the flush transaction fails, `FlushExecutor` restores in-memory record snapshots so rolled-back generated values are not left exposed after failure. Relation change markers remain pending so a full retry can plan again.

## Small Example

```php
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Record\RecordState;

// Use a PDO connection with the app_users table already created.
/** @var PDO $pdo */

$registry = new Registry();
$users = $registry
    ->collection('users')
    ->table('app_users')
    ->primaryKey('id')
    ->field('id', 'int')->column('user_id')->autoIncrement(true)->end()
    ->field('name', 'string')->column('full_name')->end();

$runtime = (new SqlRuntimeFactory())->create($pdo);
$session = $runtime->session();

$record = RecordState::new($users, [
    'name' => 'Ada Lovelace',
]);
$session->getRecords()->add($record);

$session->flush();

$generatedId = $record->getValue('id');
```

`SqlRuntimeFactory` wires `CommandExecutor` around `SqlCommandExecutor` automatically.

## Public Runtime

`FlushExecutor` is the low-level orchestration service for a flush cycle. It:

- synchronizes representation scalar fields and applies pending staged intents into ORM runtime state
- plans explicit relation changes into scalar mutations and/or commands
- flushes changed records through `FlushScheduler`
- returns `FlushResult` with sync plans and command results

`Session` is the small runtime container around tracked representations, records, and relations. It provides public entry points for staging writes, explicitly editing relations via `Session::relation()`, syncing scalar fields via `sync()`, and flushing planned persistence work.

This is deliberately not an `EntityManager`. There is no repository API, object proxy system, lifecycle event system, generated model layer, or relation cascade writer. `sync($object)` is graph synchronization only; it is not a cascade policy, orphan-removal policy, generated-key dependency sorter, or transaction boundary. `remove($object)` only removes an already-tracked representation that maps to one concrete record.

Pending write admission happens in memory before persistence. If a transaction fails, the flush executor restores record identity, values, lifecycle, and tracked representation baselines together. Admitted writes stay tracked for retry.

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
- `Session::flush()` requires `TransactionalCommandExecutorInterface` and always uses executor-backed transactions; there is no separate transaction API on `Session`.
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
