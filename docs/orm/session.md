# Sessions and persistence

## Installation

Composer installs `psr/container:^2.0` for the PSR-11 interfaces and `guilhermeaiolfi/overnight-database:dev-main` for database access. In a consuming application, register the Git repository and allow the development dependency. Composer reads repository declarations from the root project.

```sh
composer config repositories.overnight-database git https://github.com/guilhermeaiolfi/overnight-database.git
composer require guilhermeaiolfi/overnight-database:dev-main --no-update
```

## Public runtime

```php
use ON\Data\DataRuntime;
use ON\Database\Database;

$runtime = DataRuntime::fromDatabase(Database::fromPdo($pdo));
$request = $runtime->forUser($actor);
$session = $request->session($registry);
$article = $session->query($news)->to(stdClass::class)->writable($session)->fetchOne(42);
if ($article !== null) {
    $article->title = 'Updated';
    $session->flush();
}
```

A `SqlRuntimeFactory` instance accepts `create($pdo)` or `connect($config)`. The static `SqlRuntimeFactory::fromDatabase($database)` delegates to `DataRuntime::fromDatabase()`. Reads and writes share the same ON\Database instance, conversion gateway, scopes, PSR-11 container and request authorization. Calling `session()` creates a fresh `ORM\Persistence\Session` each time. Pass a registry to pin it immediately or let the first collection bind it. Reuse that session for all editable projections in one unit of work. Choose the actor first. `forUser(null)` enforces guest permissions, while the base runtime is trusted.

Use [behavior sets and bundles](../behaviors.md#composing-behaviors) to configure a runtime or one session before it starts. Subscribe [behavior methods](../behaviors.md#custom-behaviors) with `#[On(...)]`. Disabling behaviors can remove tenant and ownership checks.

### Record identity

Queries, write intents, generated keys and confirmed records use the same `ON\Data\Key`. Build it through the collection. For a composite primary key declared in the order newsId, imageId, the definition supplies the mapping to news_id, id.

~~~php
$key = $images->getKey(['imageId' => 16, 'newsId' => 9]);
$key->getValues();       // ['newsId' => 9, 'imageId' => 16]
$reference = $session->identify($images, $key);
$record = $session->recordStore->find($key);
~~~

Records use definition fields, including renamed keys. With `field('itemId', 'int')->column('id')`, `$session->load($items, ['itemId' => 7])` produces a record whose `get('itemId')` returns 7. Direct store calls such as `ingest()`, `query()` and `markCoverage()` use `itemId`. ORM commands, hooks, authorization and outcome rows all use logical fields. SQL expressions and database commands use physical columns. Wildcard results expose only declared fields.

Use `getValue()` for a single field. The stored identity is the ordered field map. The physical column map is derived from the definition. Serialization, equality and hashing still use the collection name and typed field values. Sessions reject keys from another registry. The record store partitions all indexes and slice coverage by collection instance, even for collections with equal names. Record identities and SQL relation correlation share the same strict logical key normalization after driver value conversion, requiring non-null scalars and distinguishing `16` from `'16'`.

A `Record` is an immutable observation. Later reads and writes can replace the version in the store. To read the latest managed version, call `$store->find($key)`. Compare `$first->getIdentity() === $second->getIdentity()` for row identity and `$first === $second` for the exact version. Identity is local to the collection instance. Keyless rows and pending inserts match only themselves. Use `getKey()` for a database key.

Use `$store->isDeleted($record)` to check whether this store has confirmed a deletion. A transaction can see the deletion while the session still sees the original row. Rollback discards that change. Both calls below affect only the in-memory store.

~~~php
$store->remove($record);                         // Forget the row. It may still exist in the database.
$store->remove($record, rememberDeletion: true); // Record a confirmed deletion.
~~~

Both forms remove the row from all indexes. The default invalidates complete coverage for affected slices. Remembering a confirmed deletion preserves that coverage, even when the slice becomes empty.

After deletion, `$record->get('name')` still reads the observed value if it was loaded. If a new row reuses the primary key, `$store->find($key)` returns the new row. The old observation stays deleted in that store, and its field references cannot resolve against the replacement.

A complete alternate unique tuple can locate an existing row for a partial update. An observation without a complete primary key stays local until you pass it to `$store->ingest($collection, $remainingFields, $partial)` with the missing components. If that key already exists, only fields supplied in the completion call update the managed row. Collections without a primary key stay outside the store even when they declare a unique index. This includes unkeyed through rows.

Reference each logical field of a pending insert with `$intent->ref('fieldName')`. Existing observations also support `$record->ref('fieldName')`. Use one reference per component of a composite key. A proposed key is input to the insert. The intent's `getKey()` remains `null` until commit, and the original pending target stays keyless.

```php
$parent = $session->create(['code' => 'ACME'], $accounts);
$session->create([
    'tenant' => $parent->ref('tenant'),
    'accountId' => $parent->ref('id'),
], $invoices);
$session->flush();
```

### Record values and DTO edits

A `Record` holds logical field names and canonical storage values. Each present value is a finite number, string, boolean or SQL `null`. Use `has()` to distinguish an absent field from a present null. Dates are stored as strings, enums as backing values and JSON as canonical document strings. See the [mapper guide](../mapper-runtime-guide.md#database-and-record-values) for the JSON contract.

- Supply PHP values to queries, session identities, manual loads and writes. Pass an existing `Key` in storage form. Direct record-store calls, resolved change sets, command hooks and `Outcome::getRows()` use storage values. Policy and field-generator contexts receive PHP values.
- A `RecordRepresentation` holds the PHP values observed for one occurrence. Each DTO keeps its own observation even when several DTOs share a row. Manual loads use the supplied confirmed row so pre-existing edits remain visible.
- Replace a DTO property to edit it. An unchanged property passes a strict `===` comparison without conversion. The ORM converts a replacement and writes only fields that differ strictly from their confirmed storage values. Prefer immutable objects because in-place mutation is invisible to this comparison. Database readback determines the new confirmed values.
- Editing a [flat field from a related row](representation-schema.md#which-row-a-flat-edit-updates) targets the row that supplied the field at fetch time. The session does not follow the path again to select a different row during flush.

When adopting a DTO with an explicit key, every supplied non-null key component must agree with that key, including values supplied through projection aliases. Missing components can come from the explicit key. A conflict leaves the DTO untracked and does not populate the record store.

### Writing through a field alias

Given a collection with `field('firstName', 'string')->column('first_name')`, use `as()` to expose `givenName` on the result.

~~~php
$users = $session->query($collection);
$users->select($users->id, $users->firstName->as('givenName'));
$schema = $users->getRepresentationSchema();

$user = $users->to(stdClass::class)->writable($session)->fetchOne(7);
$user->givenName = 'Grace';
$session->flush();
~~~

For array writes, pass the same projection to `create()` or `update()`. Use the projected names at each level, including on nested creates. In this example, the projection accepts `givenName`. Supplying `firstName` or another field outside the projection rejects the entire write before it is queued. Implicit identity fields remain available for identification.

Direct collection writes take logical field names. DTOs can carry additional properties, such as class defaults, without triggering this array input check.

~~~php
$session->create(['id' => 8, 'givenName' => 'Ada'], $schema);
$session->update(['givenName' => 'Mary'], $schema)->identity(7);
$session->update(['firstName' => 'Katherine'], $collection)->identity(9);
$session->flush();
~~~

The record stores only `firstName`. A field alias preserves the field's write permissions. Aliased expressions such as `x()->concat(...)->as('fullName')` remain read-only.

For a grouped projection, use the same nested shape in an array write as in the query result. A group edits fields on the same record. You can omit children to leave them unchanged or pass `null` for a nullable field. The session rejects a flattened key such as `'card.name'` and unknown children inside the group.

~~~php
$users = $session->query($collection);
$users->select('id', $users->firstName->as('card.name'));
$session->update(['id' => 7, 'card' => ['name' => 'Grace']], $users->getRepresentationSchema());
$session->flush();
~~~

### Choosing a write operation

| Task | How to do it |
|---|---|
| Edit a DTO returned by a writable query | Call `flush()` directly. Symmetric `MapFrom` and `MapTo` aliases use the runtime mapper. [DTO example](../../tests/Query/Schema/DtoDrivenQueryProjectionTest.php) |
| Insert a parent and new nested children in an array | The session passes relation entries through DTO discovery. Scalar and JSON fields retain their field conversion. [Array examples](../../tests/ORM/Persistence/NestedArrayWriteTest.php) |
| Patch an existing parent with a nested relation array | Use a separate child write or an explicit relation operation. The session rejects the nested patch. For an existing HasOne, verify the complete current membership before replacing it. [HasOne examples](../../tests/ORM/Relation/TransactionalHasOneTest.php) |
| Publish a database default into a projected DTO | Request the column during command enrichment. [Reconciliation examples](../../tests/Smoke/ScalarReconciliationTest.php) |
| Veto a write or react to a commit | Register `ReportHook::BeforeCommit` or `ReportHook::Committed`. Check the [outcome contract](#what-a-successful-flush-means) before moving external effects. |
| Restore or permanently delete a soft-deleted record, or persist audit events through `Auditable` | Use `SoftDeletes::restore()` and `forceDelete()` for a separate flush, or stage a keyed `perform()` in the current session. Mandatory audit entries run before commit. Best-effort entries run after commit. See the [working example](../behaviors.md#runnable-standalone-example). |

The dependency plan orders each insert before commands that use its result. Each flush uses a private copy of the record store. Each command updates that copy and its indexes before the next execution hook runs. If a check fails or a hook vetoes the transaction, the session discards the copy and keeps the pending edits for retry. After SQL commit is confirmed, the session swaps in the new state before running `BeforeReconciliation`. At that point a lookup sees the committed row, while the DTO still holds its earlier projection.

Collections can declare a schema-qualified table such as `crm.posts`. With the `app_` prefix, ON\Database addresses the table as `crm.app_posts`. Column expressions use the query alias or `app_posts` for an unaliased target. [SQLite coverage](../../tests/Database/Query/SchemaQualifiedTableTest.php) exercises reads, scoped writes and bulk operations with a homonymous table in another schema.

## When hooks run

A session checks that the connection is idle before invoking the first flush hook. The initial plan runs outside the transaction. All command enrichment runs inside the transaction, including the first round. An enrichment failure therefore triggers rollback. A later round scheduled by an `After` hook plans and enriches inside that same transaction and can see earlier writes.

- The entire batch of change sets is frozen before the first planning hook. Add or replace commands during `Plan`. Use `primaryCommandFor()` to inspect the current command. Ordering with `after()` only references commands in the plan or completed in an earlier round.
- Declare dependencies during planning. Once ordered, each command runs its enrichers, including the default [field generation behavior](../behaviors.md#field-generation), immediately before execution. They can use earlier command results when setting values, conditions and requested return fields. The executor freezes it after enrichment. Freezing it during planning is rejected.
- Schedule additional changes through `AfterExecution::schedule()`. The session checks the registry of commands, change sources and relation targets, including scheduled work. A failure in a later round rolls back earlier writes.

For flat projections, `$intent->create('company')` can link a direct relation. A deeper creation such as `create('company.city')` is rejected before execution. Create the city through its immediate owner. Updating a mapped nested source with an explicit key remains supported.

An enrichment hook can return a closure to continue in the next round. For a required input, return `$scope->retry($continuation, new RuntimeException('Missing input'))`. The dispatcher raises the error only if every pending hook fails to make progress through the final round. This lets another behavior supply the value later in the same round.

A self-reference can use a PHP-generated field from the same update. If the database generates that field during the update, the session rejects the inferred assignment before SQL. The value becomes known only after execution, and issuing a second update could run the generator again.

### Observing planned relations

Register `RelationHook::Planned` on the collection that owns the relation. It runs after relation planning and before ordering in each round. The first argument implements `RelationMutationInterface` and exposes `getOwner()`, `getRelation()` (the name), `getTargets()` and `getOrigin()`. The second argument is a `RelationObservation` scope. It provides the relation definition, read-only record index and current records. Use `reference($key)` to reuse a known record or obtain an attempt-local reference without loading a row.

For example, setting a user's profile can produce a `RelationUnlink` for the previous profile and a `RelationLink` for its replacement. A many-to-many replacement can produce a `RelationReplace` for collective removal followed by a `RelationLink` for each target that needs a planned write. A link identifies the related item even if the command writes a pivot row. A `RelationUnlink` can carry an `occurrence` identifying the particular pivot record when an item occurs more than once.

```php
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationUnlink;

$session->forCollection('users')->on(RelationHook::Planned, static function (
	RelationMutationInterface $mutation,
	RelationObservation $scope,
): void {
	if ($mutation instanceof RelationUnlink && $mutation->getRelation() === 'profile') {
		$scope->metadata('audit.reason', 'profile removed', subject: $mutation);
	}
});
```

The hook runs once for each local mutation associated with a command. Use `$scope->observe(new RelationUnlink($profile, 'account', $user))` or the corresponding `RelationLink` to notify other planning hooks. The session groups observations by owner, skips duplicate and explicitly submitted links, and sends frozen `Origin::Inferred` change sets to `PlanHook::Plan`. Observations do not issue writes, authorize commands or start another round of relation planning. Check the outcome to find out whether a write applied.

### Hook execution and continuations

`HookDispatcher` calls each handler with `($subject, $scope)`. Return a closure to continue at the same hook point with the same arguments. Returning `null` or finishing without a return value completes the handler. The scope expires after dispatch, including when a handler throws.

A completed handler, a changed metadata value or a change detected during command enrichment lets pending handlers run another round. Use `$scope->reportProgress()` when a dependency has advanced outside that state. Reporting progress unconditionally can keep a continuation running indefinitely. If a round makes no progress, the dispatcher offers one final round with `$scope->isStalled()` set to `true`. During enrichment, use `$scope->retry($handler, $reason)` to raise the supplied exception if the dependency remains unresolved.

### Sharing metadata between hooks

Each hook point gets its own `HookScope`. The scopes share one `Metadata` object for the duration of the flush, including scheduled rounds and hooks on other collections. A retry starts with a new object.

`HookScope` needs only metadata. Before flush, after synchronization and after commit, handlers can exchange messages without access to the persistence attempt. Hooks that work with records or commands receive a `FlushScope` subclass such as `Planning` or `AfterExecution`. Status handlers receive `FlushStatus` with the error, stage and outcomes.

Call `metadata($key, $value)` to write a value for the attempt and `getMetadata($key, $default)` to read it. For example, a hook receiving a timestamp can send a request ID to a hook receiving a boolean. Neither handler needs to keep a reference to an earlier object.

```php
use ON\Data\Hook\HookScope;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;

$session->on(FlushHook::Before, static function (DateTimeImmutable $now, HookScope $scope) use ($requestId): void {
	$scope->metadata('audit.request', $requestId);
});

$session->on(FinishHook::Finished, static function (bool $committed, HookScope $scope) use ($audit): void {
	$audit->finish($scope->getMetadata('audit.request'), $committed);
});
```

Pass `subject:` to associate a value with a specific object, such as a change set, relation mutation, command or outcome. These entries are separate from attempt-wide values, even when they use the same key. The next example reads the reason attached to the mutation above.

```php
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;

$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $scope) use ($audit): void {
	if ($outcome->applied()) {
		foreach ($scope->getMutations($outcome->command) as $mutation) {
			$reason = $scope->getMetadata('audit.reason', subject: $mutation);
			if ($reason !== null) {
				$audit->record($reason);
			}
		}
	}
});
```

Keys are literal strings. Use a package-specific prefix. A stored `null` is distinct from a missing key. Subject-specific metadata follows object identity. A replacement command inherits the previous command's entries, with its own entries taking precedence. Shared values can be changed by other hooks, so keep authorization checks and trusted state private. The `After` hook still runs inside the transaction. Use a transactional audit sink or defer external work until commit.

## Existing links and generated fields

Ordinary creates are strict. When replacing a relation, the executor checks each requested membership against the transaction store after preceding writes. Calling `identify()` alone does not confirm a row exists. For a unique pair of endpoints, the database can confirm an existing link without updating its attributes. An unrelated unique conflict or ambiguous match fails the flush.

The pivot record can be partial. A generated ID or database timestamp uses the same field definitions for new and existing rows. For example, `autoIncrement(true)` already registers an insert generator. An unrelated `note` stays unloaded unless a hook requests it, a dependent command references it or an agreement requires it. A wildcard requests visible fields. The write scope still applies. Reading an existing row also requires `Get` permission for keyed rows or `List` for keyless rows, including access to the returned fields. Only stored values can satisfy dependent writes after a conflict.

Use `$outcome->wasInserted()` and `$outcome->wasRecovered()` to distinguish the two results. `$outcome->getKey()` returns the actual insert key, including explicit or generated composite components. A keyless row returns `null`. In an execution hook, `$scope->getResult($target)` gives the insert observation. Use `$scope->resolve($target->ref('field'))` for a field that a later command may have changed.

## Flush outcomes

| Outcome | Session behavior |
|---|---|
| Confirmed rollback on transactional tables | Keep the pending batch available for a corrected attempt. |
| Indeterminate transaction | Block further flushes in this session. Inspect the database before deciding what to retry in another session. |
| Confirmed commit, then a hook fails | Report a post-commit error. Never replay the committed batch. |
| Reconciliation fails after commit | Discard the session and reload confirmed state. |

### What a successful flush means

The session returns `true` on success, including when synchronization produced no changes. In that empty case the session skips the transaction, calls `Finished(false, $scope)` with no error and no outcomes and skips both `BeforeCommit` and `Committed`. Code that must run on every attempt belongs in `FinishHook::Finished`. A forced rollback after execution returns `false` when the rollback is confirmed. A veto or a database error raises an exception.

`OutcomeHook::RolledBack`, `OutcomeHook::Indeterminate` and `FailureHook::Failed` receive the exception as their first argument. `FinishHook::Finished` receives a boolean indicating whether the database committed. All four receive a `FlushStatus` scope as the second argument. Use `getStage()`, `getError()` and `getOutcomes()` for the failure stage, original exception and outcomes so far. The stage and error are `null` on success. A post-commit failure can have both a confirmed commit and an error.

Use `ReportHook::BeforeCommit` for a check that can still veto the writes. After commit and successful reconciliation, independent `AfterReconciliation` and `Committed` observers all get a chance to run, even if an earlier observer throws. A failed cache invalidation, for example, must not prevent a second observer from receiving confirmation. The caller receives a `PostCommitException` with the first hook error as its cause. If reconciliation itself fails, the session skips both points and reports `reconciled === false`. Discard that session. In either case the database has already committed.

### Transaction hooks

The second argument of `ExecutionHook::After` is an `AfterExecution` scope. Its record lookup and SQL query see the writes already executed in this transaction. The session store and tracked DTOs still reflect the last commit and pending edits. Use `schedule()` for changes in this transaction. The second argument of `ReportHook::BeforeCommit` is a read-only `BeforeCommit` scope. Both scopes and queries created through them expire when their hook finishes.

```php
$session->on(ReportHook::BeforeCommit, static function (array $outcomes, BeforeCommit $tx) use ($posts, $key): void {
    $record = $tx->getRecord($key);
    $row = $tx->query($posts)->fetchOne($key);
    if ($record?->get('title') !== $row['title']) {
        throw new RuntimeException('Unexpected title');
    }
});
```

`FlushHook::Before` can queue intents for the current batch. After capture and until commit, session writes, writable hydration, manual loads and adoption raise `LogicException`. Queue future work in `ReportHook::Committed`. Recursive `flush()` calls are rejected throughout the lifecycle. Direct SQL that changes managed rows bypasses the transaction store and reconciliation.

For a creation, correcting the key on the input DTO after a failed insert changes the next attempt. An explicit `identity()` must still agree with that DTO. The key of an existing record stays fixed. Synchronization and planning resolve previously unknown related records through the same attempt-local lookup. See the [identity tests](../../tests/ORM/Persistence/AttemptIdentityTest.php).

During `BeforeReconciliation`, the committed store is visible but still locked. `identify()` can resolve known rows. Wait for `Committed` to attach new projections. See the [isolation tests](../../tests/ORM/Persistence/FlushIsolationTest.php).

After a confirmed rollback the captured intents are editable again by `RolledBack`, `Failed` and `Finished` handlers. After commit, `AfterReconciliation` and `Committed` can attach projections from the published state. Mutating internal records or projection baselines directly bypasses session guarantees.

## Relationship coverage and field conversion

Schema generation consumes the foreign keys described by each relation, independently of the configured persistence planner. A HasMany can describe a physical foreign key even when no ORM can write through that relation. A FirstOfMany is a derived view and contributes no constraint of its own. A custom derived subclass of HasMany that introduces no physical relationship should return an empty list from `getForeignKeySpecs()`. See the [schema tests](../../tests/Database/Schema/RegistrySchemaBuilderTest.php).

Declare the database's update action with `->onUpdate('cascade')`, `->onUpdate('set null')` or `->onUpdate('set default')`. After a keyed or bulk update, the session follows these constraints through unloaded tables and checks tracked dependents in batches before execution hooks or later commands run. It refreshes only previously observed fields. A moved primary key invalidates the old observation and any complete slices that depended on it. Reload the relation to discover the row under its new key. The session cannot infer undeclared constraints. See the [cascade tests](../../tests/ORM/Execution/UpdateCascadeTest.php).

A complete, unrestricted read establishes full membership, including an empty result. Loading individual children or a filtered page only establishes those observations. A successful link confirms that pair. Neither a recovered insert nor a replacement request proves that all children are known.

The session applies changes in execution order. For example, a bulk move after `replace([])` can add a child that the session has never seen. The move invalidates affected index coverage immediately. When a writable projection needs the final replacement membership, the session verifies it under the read scopes before commit, batching owners by relation. Without proof, `navigate()` can return partial or unknown coverage. Reload the relation for a complete view.

After commit, the same reconciliation pass handles selected and newly discovered relations. A filtered projection keeps its own membership limits. Ordered lists retain their order and separate occurrences of a shared target. An edit made after capture remains on the object for the next flush. See the [replacement tests](../../tests/ORM/Relation/ReplacementOrderTest.php).

An existing owner needs a complete baseline before changing a HasOne reference. Both a joined read and a separate read can establish that baseline. An unfiltered left join with no matching child proves the relationship is empty for that owner. A scope can hide a child, so an empty result under a restrictive scope leaves the baseline partial. The [HasOne tests](../../tests/ORM/Relation/TransactionalHasOneTest.php) also demonstrate how to release a unique foreign key before linking the new child, while keeping the previous record available on rollback.

Pass a custom `ConversionGateway` to the session via `gateway: $gateway`. The default query executor, DTO mapper, write executor, bulk query translator and scope translator use the same gateway. A caller-supplied `queryExecutor` owns its read conversions. The [conversion tests](../../tests/ORM/Execution/WriteConversionTest.php) cover JSON, date and time fields, generated values and a custom key mapping. For example, a PHP identity of `'a1'` can map to `'db:a1'`. The internal key, record store, relation endpoints and predicates use `'db:a1'`. Both `$query->fetchOne('a1')` and `$query->fetchOne($record->getKey())` expose `'a1'`. The latter reuses the canonical identity without applying the PHP encoder twice.

The ORM calls `ON\Database` through `$database->insert($command)` and requests every generated field it needs, including missing primary key components. The database layer discovers physical keys and chooses how to retrieve the stored values after immediate triggers. No identity hints are required. Without native returning or an automatic identity, fallback requires a complete, usable unique index in the database. Declaring a key only in Data cannot establish database uniqueness. After external schema changes, call `$database->clearSchemaCache()` before new writes. For a DELETE by identity with a requested projection, ON\Database returns the removed row using native support or a guarded locking read. A missing match exposes no row. These operations can use a savepoint within the flush transaction. See the [generated key tests](../../tests/ORM/Execution/GeneratedIdentityTest.php).

### Bulk writes

Bulk updates and deletes require an effective user filter or an explicit `all()`. A required scope alone cannot authorize a bulk write. For example, `notIn([])` matches every row and cannot satisfy the filter requirement. Calling `all()` still preserves required scopes. See the [bulk filter tests](../../tests/ORM/Execution/BulkWriteFilterTest.php).

Use `$session->bulk($collection)` when the same change applies to a selection. A simple update with no tracked candidates, generated fields or extra checks can run as one statement without hydrating records. A hook sees one collective command. This path cannot stand in for separate authorizations, distinct values or per-record dependencies.

ON\Database chooses how to verify a write. The session uses the same read mode for tracked rows and tenant checks as the database executor uses for the update. Support for FOR UPDATE alone does not determine whether verification needs a lock.

For a plain bulk update on MySQL or MariaDB, the session checks tracked keys against the filter with a locking read. It reads back only the matching tracked rows, even if another connection already stored the requested values and the UPDATE reports zero changes. The session publishes the refreshed fields to records and writable DTOs after commit. This subset cannot establish the total match count, so `matchedRows` remains null unless the database reports it.

Scoped bulk updates can require every matching identity for authorization and final tenant validation. On MySQL and MariaDB, ON\Database locks the matching keys, restricts one UPDATE to those keys and the original predicate, then reads the stored values in batches under the post-write scope. Each read verifies every expected key. A missing key triggers an identity-only probe to distinguish a lost key from a rejected row. Tenant validation still runs after all scheduled commands. A repeat of the same value can report zero affected rows and a positive `matchedRows`. Local scope and tenant checks use current reads, even when the transaction already has an older snapshot. A failed check rolls back the flush. See the [MySQL tests](../../tests/ORM/Execution/BulkUpdateReadbackTest.php).

Locked readback requires a stable, non-null unique key, bound assignments and a repeatable filter on the target row. Subqueries and raw predicates are unsupported. All key components and the original parameters must fit in a single UPDATE (65,535 parameters on MySQL). Larger selections fail before the UPDATE. Use smaller, explicitly filtered batches when needed.

The session reuses the final values for tracked records and their DTOs after commit. Internal synchronization fields stay out of the hook projection. On engines with reliable native RETURNING, the session can identify tracked candidates before writing. A trigger may skip a candidate or change the stored values. The session evicts unconfirmed candidates on protected updates and uses ON\Database readback for database-generated fields. See the [bulk write tests](../../tests/ORM/Persistence/BulkWriteConditionsTest.php).

Clearing relationship coverage only withdraws the guarantee that all matching records are known. It does not refresh records, secondary indexes or DTOs already handed to callers. Declare columns changed by the database through field generators. If a trigger moves rows through an undeclared field or changes other rows, reload the affected data in a fresh session.

When a write moves a child to another owner, a later collective operation in the same transaction must consider that move. [Correlated publication tests](../../tests/ORM/Execution/CorrelatedPublicationTest.php) compare persisted rows, the live record index and DTO fields after rollback and retry.

## Updates by identity

For a single record, ON\Data supplies the stable physical key, write filters, requested result columns and any required scope to `ON\Database\Database::executeUpdateByKey()`. ON\Database owns the execution strategy and returns the driver count, matched count and final rows. The session uses the matched count to validate the command. Updating an unchanged row can match one record even when the driver reports zero changes.

A condition on the old title applies only to the original match. A required tenant scope applies to the write and to the final read. The session denies a match whose key or required scope can no longer be verified. A predicate such as `tenant_id = 7` can be added directly to the target's WHERE clause. A scope depending on a joined account needs a separate membership test. Preserve its correlation and all policy filters. A driver's fallback can reject such a predicate when it cannot establish a reliable match.

The session requests the key, written columns, declared generated columns and explicitly requested fields. Reading the final row also observes SQLite AFTER triggers. A trigger that changes unrelated columns requires those columns to be declared or requested. The record store receives converted values. The extra internal columns do not broaden the projection exposed to outcome hooks. See the [identity update tests](../../tests/ORM/Execution/ScopedIdentityUpdateTest.php).

For example, if an update requests only `id` and a trigger uppercases the submitted `label`, the outcome still contains only `id`. In the execution hook, `$scope->resolve($record->ref('label'))` and dependent writes use the converted value already read for that update. A known SQL NULL resolves to `null`. When the value is unavailable, resolution returns the original `ValueRef`. A newer unresolved assignment prevents fallback to an older value. The [regression tests](../../tests/ORM/Execution/ProvisionalFieldTest.php) cover both cases.

MySQL and MariaDB normally use a locking read, the guarded UPDATE and a final read. This path accepts repeatable filters on the target row. A nonpersistent connection opened by ON\Database with `options: [PDO::MYSQL_ATTR_FOUND_ROWS => true]` can skip the first read and accept relational filters. This changes the count reported by the driver for all updates on that connection. A repeated value reports one affected row in that mode. An externally provided PDO uses the conservative strategy.

No table engine is required or inspected. On a nontransactional table such as MyISAM, a failed final check or rollback can leave writes in the database. Other sessions can modify the row between statements. After a failed flush involving such tables, inspect the stored rows before retrying and reload the session.

## Ordering explicit writes in a flush

Suppose image 10 belongs to article 1. Moving it to article 2 and then calling `replace([])` on article 2 removes the image from that article. Reversing the calls leaves it attached to article 2. Removal deletes an exclusive child or clears a nullable foreign key. The database and the tracked record must agree after commit.

The synchronizer keeps explicit writes on either side of a replacement or bulk operation separate for the affected collection. For many-to-many replacement this includes the pivot collection. Two patches to an unrelated collection can still merge. The orderer respects these boundaries alongside dependencies on generated keys and explicit command dependencies. Contradictory dependencies fail the attempt.

This rule applies to submitted operations. Synchronization observes each attached DTO once. If the same DTO is submitted repeatedly, its final changes belong to the last explicit submission. The session cannot reconstruct the order of PHP property assignments. Existing rules for mixed `attach()` and `detach()` calls still apply. See the [ordering scenarios](../../tests/ORM/Execution/CorrelatedPublicationTest.php) and [pivot tests](../../tests/ORM/Execution/WriteConversionTest.php).

## Authorizing a nested creation

A news policy can cover the `images` relation when a user updates an article. A new image discovered under that article carries the parent operation and relation into the child policy. An explicit image creation still requires its own permission, even when the same DTO appears under the article. Supplying `news_id` alone never grants access. A child veto, a denied parent or an out-of-scope article blocks the write. A shared child must pass every submitted path.

Coverage is limited to a new DTO under a root operation through an unfiltered relation whose child INSERT writes a foreign key to the full parent primary key. Existing children, many-to-many links, replacements, keys on the owner and deeper inferred chains receive no grant from this mechanism. A generated root identity is resolved before checking the link. Each attempt checks the parent and the final payload again. This costs additional reads to check the parent and verify the stored child under the expected key and scopes, including after a trigger. A mismatch aborts the transaction. See the [policy tests](../../tests/ORM/Execution/NestedWriteAuthorizationTest.php).

## Relation edits and previous values

When a flush updates a join key and attaches a child through that key, the link write uses the value produced by the key update in the same transaction.

Suppose the complete set of image keys was `[10, 11]` and the request changes it to `[10, 12]`.

- `RelationEditor::diff()` reads the staged relation state. For this edit, `getAdded()` contains record 12 and `getRemoved()` contains record 11. Calling `diff()` does not fetch a row. The editor also exposes clearing of a single-valued relation. Previous field values need a separate read.
- A collective replacement can delete exclusive children or clear nullable foreign keys. A full replacement also covers children linked since the original selection. Use `detach()` to remove only selected children.

### Affected records

```php
use ON\Data\ORM\Execution\Outcome;

$session->forCollection('images')->afterDelete(function (Outcome $outcome): void {
    foreach ($outcome->getRecords() as $image) {
        if ($image->status === 'protected') {
            throw new DomainException("Cannot delete image {$image->id}");
        }
    }
})->returning('status');
```

Use policies for access decisions. An authorized collective physical delete checks the collective permission and then each actual deleted key before dispatch, including exclusive child removals from `replace()`. A veto rolls back the attempt. The hook above illustrates an additional application invariant. It runs inside the transaction, once per physical DELETE command, including a zero-match command when allowed. An UPDATE that clears a link or implements a soft delete does not produce DELETE preimages.

Per-key authorization and delete subscriptions require ON\Database to return the affected rows. For large deletes this consumes memory proportional to the number of matches. Without either requirement the session checks only tracked candidates for removal.

Each subscription receives the full primary key and its own requested logical fields in canonical storage form. Omit `returning()` for identities only. `getRecords()` maps the outcome rows to detached snapshots. Missing fields throw on access. The database retrieves the combined projection once and the ORM keeps additional fields out of other hooks and reports. A hook needs list and field permission. If the write does not enforce all required read predicates, the attempt fails closed. No deleted record is loaded afterward.

The optional second argument is `AfterExecution`. Use it to schedule transactional changes. Results remain provisional until commit. Defer external effects to confirmed publication or a transactional outbox. Regular execution and report hooks can use `getRecords()` on their own outcome projection. UPDATE rows describe the resulting values, not an old-value history.

### Choosing the evidence for a relation change

| Question | Available evidence | Limit |
| --- | --- | --- |
| What did the caller request? | Explicit links, replacements and local edits | A draft may have no key yet. |
| What changed in this projection? | Compare membership with its own baseline | A filtered list says nothing about omitted rows. |
| Which rows match a write? | Scoped inspection in the transaction | Add conditions on owner, version or status during enrichment. The command is frozen by `BeforeExecute`. |
| What succeeded? | Command outcomes after commit | A rolled-back attempt has no confirmed effects. |

When checking affected keys, request the required returning fields during enrichment and compare the outcomes in `BeforeCommit`. A mismatch can still abort the transaction. Matching keys alone cannot prove previous field values.

A transfer requires permission to update the child. Removing an exclusive child requires deletion, clearing a nullable foreign key requires an update, and unlinking a many-to-many member concerns the pivot. The [SQLite regression tests](../../tests/ORM/Execution/AffectedRecordsTest.php) replace 50,000 links with one retained child. Without per-key authorization or delete hooks, deletion uses four prepared statements and clearing nullable keys uses five. Neither path registers unseen children in the store. With authorization enabled, the exclusive removal uses three statements and checks all 49,999 returned keys inside the transaction.

## Relation handlers

Use the [relation metadata keys](../definition-extension-guide.md#relation-loaders-and-planners) to override a handler. Query and ORM share the registry owned by the relation's collection.

- `Session::query()` and `Session::loadRelation()` use the same `ON\Data\Query\Relation\Loader\LoaderInterface` and session container. A standalone query uses `SimpleContainer` to construct loaders without required arguments when no container is supplied. The [session tests](../../tests/ORM/Relation/SessionRelationMetadataTest.php) cover custom factories, explicit loads, copies and related queries.
- `Session::navigate()` and reconciliation use the same read-only record index. A loader implementing `MatchesByKeyInterface` permits navigation through `RelationPath::navigationPath()` without constructing a service. A single unrestricted link also permits [inverse observations](../behaviors.md#inverse-relation-observations). For a custom rule, implement `ON\Data\Record\RecordNavigatorInterface` on the loader. The session resolves it through the same services and passes a `RecordIndexInterface`. Navigation must use confirmed records only and must issue no SQL. A custom navigator alone grants no inverse inference. Without either guarantee navigation returns unknown coverage.
- Implement `ON\Data\ORM\Relation\Planning\RelationPlannerInterface::plan($relation, $mutation, $planning)`. The `Planning` scope expires when the planner returns. Use `getRecords()` for read-only navigation, `addCommand()` for a new command, and `assign()` to merge inferred assignments with a primary command. The scope associates these commands with the submitted `RelationMutationInterface` automatically. Use `$planning->getCurrent($record)` for the current attempt's version of an endpoint. In a replacement, wrap each individual target write in `$planning->link($target, $callback)`. The callback receives the individual `RelationLink`. Use `unlink()` for individual removals. [Observers](#observing-planned-relations) receive these local operations while authorization and ordering retain the original submission.
- Use `$planning->upsert($collection, $values)` to reuse a pending or existing row by a complete declared unique key. It returns a command or `null` when no write is needed. Two references to the same pending target and field match before key generation. A missing or null key component alone cannot establish identity.

## Atomic record operations

`RecordStore::query($collection)->where('field', $value)->getAll()` returns matches in the same order as `RecordStore::query($collection)->getAll()`. `where()` uses exact canonical scalar equality, hits unique or secondary indexes, and tracks slice coverage; `filter()` runs a PHP predicate in memory (slower scan) and always reports `RelationCoverage::Unknown`. Updating an existing record preserves its place, even when it leaves a matching slice and later returns. Forgetting and reattaching it puts it at the end. Rollback restores the original order. Each selected relation keeps its own ordering and pagination in its parent's `RecordRepresentation`. Two writable queries can show the same children in opposite orders. Use the selection for display order. The store index reflects registration order only.

`RecordStore::atomic($operation)` returns the callback result. If the callback throws, the store restores membership, key and secondary indexes, coverage and the previous versions in the store. Versions retained by a caller keep the values they observed, even if the operation rolled back. An inner failure can be caught and retried. A successful inner operation remains subject to outer rollback.

A writable query fetches and maps its objects before the session merges their records, relation membership and attachments. Each managed read — writable queries, graph adoption, explicit relation loads and manual loads — validates and prepares all observations first, publishes records and key slices atomically through `RecordStore` (`atomic()` for multi-record batches, direct `ingest()` / `identify()` for single rows), and then attaches the validated DTO observations. Failure during mapping, preparation or unique-key validation leaves existing rows, indexes, coverage and attachments untouched. A successful independent read inside a DTO constructor keeps its own results if the outer mapping fails.

`RecordStore::atomic($operation)` covers store-only rollback for direct store callers. Flush execution uses an isolated store transaction until SQL commit. Run `composer bench:store` with PDO SQLite to measure first-write allocations, 10,000 sequential loads/adoptions/fetches and a writable fetch into a populated session.

## Selection baselines

A writable query uses each occurrence's selected PHP values as its edit baseline. The DTO must preserve those values and their types. For example, keep `'007'` in a string property and use `getCode()` to display `'REF-007'`. A constructor that replaces `'007'` with `'REF-007'` or a property that coerces it to `7` fails attachment. The ORM cannot infer how to convert an edit like `'REF-009'` back to `'009'`. Use a reversible field type or a writable computation for editable transformations.

`$session->representations->getRepresentation($dto)` returns the current observation. After a successful edit, retrieve it again to see the new values. A retained observation keeps its original fields, sources and relation membership. Unselected defaults and adopted values remain separate from confirmed fields. Ignoring an object affects its participation in synchronization, leaving its observation intact.

The store combines fields from selected sources and relation loaders by declared identity as rows arrive. Each supplied field replaces its previous value, including when the new value is null. Omitted fields keep their values. Aliases for the same field within one source row must agree. A failed fetch, mapping or attachment restores the previous values, indexes, slices and attachments.

A known-key relation load uses the same publication process. The owner tuple is only a correlation input. Unkeyed through rows supply neither persistent identities nor complete through-row coverage.

Declare database-generated pivot identities explicitly with `autoIncrement(true)`. Ordinary creates use a strict INSERT. A unique membership uses `ON\Database`’s `insertOrMatch($command, $matchColumns)` with the physical endpoint columns and an explicit return projection. On a duplicate, only the endpoints identify the stored row. Other values apply only to a new link, even when one would conflict with a different row. A successful match publishes the stored identity without changing either row. If no link matches, the duplicate error propagates. SQL Server does not support this matching operation.

A projection can know its related endpoints even when the through collection has no primary key. For unique endpoint pairs, the database establishes whether a link exists. Attaching the same pair again preserves the existing row and its attributes in the database, even without a tracked DTO. To load an additional attribute from an existing link into the store, request it with `$command->returning->add('note')` in the through collection's enrichment hook. A confirmed targeted unlink removes that endpoint. For attaches and replacements on tracked owners, the session verifies visible membership before commit using scoped list queries batched by relation and owner key. These queries run with the session's read permissions. Projections of the same owner share the result. Filtered projections retain their limited coverage, and reconciliation runs without querying the database.

A direct write to an unkeyed collection may lack enough information to identify which owners changed. In that case the session withdraws the completeness guarantee for affected paths without inferring that their membership is empty. Reload the relation to obtain current membership.

After commit, the session maps confirmed values back into the same DTO using the selected paths as input keys. Use `#[MapFrom('manager'), MapTo('manager')] public string $label;` for a two-way alias. `MapTo` alone only changes output. A custom mapper exposing private values needs a writer that can update the instance. Declared groups use recursive mapping so updates preserve unselected siblings.

If a confirmed value cannot be assigned, `flush()` throws `PostCommitException` with `reconciled === false`. Inspect `$error->getPrevious()` for the mapping failure. The database has committed and some objects may already have changed. Fix the DTO or writer and reload through a new session. Do not replay the batch.

Each writable object retains an ordered list of canonical records and coverage for each selected relation path. Loading all images, a one-image page and the latest image can share a record while preserving three different results. A filtered singular result stays empty after an unrelated flush even if another projection contains a matching foreign key. Reconciliation can remove a confirmed missing link. It does not run a query to choose a new winner for a derived relation. Plain query results need no projection tracker.

## Editing a to-many projection around replace()

Calling `replace([11, 12])` records the requested set and observes the local membership of participating projections. It leaves the objects untouched until a successful flush. Appending a tracked member 13 afterwards produces `[11, 12, 13]`. Appending it before the call produces `[11, 12]`. A later local removal drops a kept member. The comparison uses record identities and does not query the database or discover drafts that the replacement superseded. A rollback preserves the original observation for retry. A later replacement on the same owner and relation supersedes the pending one. Opposite edits to the same member in independent projections after that call raise a conflict.

Each flush compares current membership with the observation taken at the last replacement. An edit undone before synchronization has no effect. After rollback, a retry recomputes the differences, including any new edits. Planning and reconciliation use the same ordered targets.

A replacement applies to the entire permitted set, including members added in the database after the read. A targeted `detach(11)` only removes member 11. The requested order guides reconciliation of complete projections with confirmed membership. It does not persist a sort column or expand a filtered projection.

For repeated products, `replace([10])` keeps every order item for product 10. The replacement names products. Each subsequent local removal names an individual item, even on a page showing only one of several items for the same product.

```php
// The full order has slots 1 and 2. This page contains only slot 2.
$session->relation($order, 'products')->replace([10]);
$page->products = [];
$session->flush(); // Slot 1 survives. The page stays empty.
```

An earlier local removal is superseded by the replacement. Reconciliation uses the surviving item identities in each projection. If no matching object remains, it reports `UnrepresentableMember` and leaves the projection partial. A rollback preserves the replacement snapshot for retry.

When the endpoints allow repeats, load at least one existing item for each product you want to retain. Otherwise the planner cannot tell whether inserting a link would duplicate one. A partial read can establish that a product belongs to the order while leaving the number of items unknown. Use `clear()` for an intentional whole-set removal.
