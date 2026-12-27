# Upgrade Notes

## Compiled array paths

Use [compiled array paths](docs/mapper-runtime-guide.md#compiling-repeated-array-paths) to reuse a dotted key list or explicit destination segments across rows. Existing array mapping behavior is unchanged.

Custom loaders should use `$load->getColumns()` and `$load->extractRow($row)` for logical fields only. To submit a full row including expressions, call `$load->putRow($row)`. The former `FetchMapping::extractRow()`, `splitRow()`, `splitValues()` and array-returning `columnsFor()` were replaced by internal branch plans. Use `$load->readField()` for record fields in place of `LoadBranch::readValue()`. See [relation loading](docs/query/relation-loading.md).

## Direct `Load` submission API (removed `LoadStore`)

`ON\Data\Query\Relation\LoadStore` and `Load::$store` were folded directly into `ON\Data\Query\Relation\Load`. Replace `$load->store->references()`, `$load->store->put(...)`, `$load->store->putRow(...)`, `$load->store->putTarget(...)`, and `$load->store->extract(...)` with direct calls on `$load`.

## Definition-owned logical field aliases

`getKeyFromRecord()` now accepts logical aliases of primary key fields and rejects conflicting aliases with `InvalidPrimaryKeyException`. Named keys supplied directly to `getKey()` still require the declared primary key names.

`CollectionInterface::getFieldAliases()` and the internal `ON\Data\Record\expandFieldAliases()` helper were replaced by `CollectionInterface::fieldAliases(): ON\Data\Definition\Collection\FieldAliases`. Use `canonical()`, `canonicalTuple()`, `group()`, `expandNames()`, and `expandValues()` for logical alias identity, grouping, and canonical PHP conflict validation without touching physical column names.

## Consolidated `TagSet` and `QueryTags`

`ON\Data\Query\Tag\TagSet` has been removed. Both `ON\Data\Query` and `ON\Data\ORM` now use `ON\Database\Query\Tag\TagSet` as the single immutable tag value object, and `WhereArguments` no longer converts between two `TagSet` types. `ON\Data\Query\Condition\ConditionTag` and `ON\Data\Query\Selection\SelectionTag` remain unchanged in their logical namespaces.

- Replace imports of `ON\Data\Query\Tag\TagSet` with `ON\Database\Query\Tag\TagSet` for values and type hints.
- Use `ON\Data\Query\Tag\QueryTags` for logical-query validation and immutable set operations not defined on `ON\Database\Query\Tag\TagSet`: `QueryTags::of()`, `normalizeTag()`, `matchesPrefix()`, `hasPrefix()`, `hasAnyPrefix()`, `withAdded()`, `without()`, `withoutPrefix()`, and `equals()`.
- On `TagSet`, inspection methods are `hasTag()`, `hasAnyTag()`, and `hasAllTags()` (replacing `has()`, `hasAny()`, and `hasAll()`). Calling `hasAllTags()` with zero arguments returns `false` across both `TagSet` and logical `ConditionItem` / `SelectionItem`.
- Logical query prefix operations (`QueryTags::hasPrefix()`, `withoutPrefix()`, and `SelectQuery` / `RelationRef` / `Join` / `ConditionList` / `SelectionList` prefix methods) continue to match `.` boundaries only and reject empty dot segments (even on pre-built `TagSet` instances). ORM commands, `ChangeSet`, and `SelectTranslator` policy enforcement continue to use `ON\Database\Query\Tag\TagSet::hasPrefix()`, which matches both `.` and `:` boundaries (keeping `policy:xyz` mandatory).
- `SelectTranslator::translateBulk()` now returns `'tags' => TagSet` directly on direct-mode condition entries instead of `list<string>`.

## Contextual record reads and value semantics

Use `$record->get('images', $dto)` and `$record->has('images', $dto)` for a tracked selection and `$record->get('id')` / `$record->has('id')` for a canonical field on its owning record (`Record::read()` has been consolidated into contextual `Record::get()` and `Record::has()`). Review [contextual reads](docs/read-write.md#reading-through-a-representation) before using selected values across projections. Custom field types must convert mutable input into immutable canonical values, including nested elements. The built-in `json` field normalizes decoded objects and arrays into detached JSON values. The `text` field accepts scalars, null and stringable objects, converting the latter to strings. Use a dedicated field type for other structured values. Store rollback now restores attachments created inside nested reads.

## Direct loading

Implement `WritableResultHandler::records(): ?RecordStore` and `WritableResultHandler::attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void`. Return the destination store for direct contextual binding without `FetchedRow` allocation, or return `null` from `records()` to continue receiving `FetchedRow` trees and observations through `track()`. Structured queries now materialize through contextual `Record::has()` / `Record::get()` directly from the loaded records. Intentional edits to otherwise writable, authorized, unambiguously mapped unselected fields on a tracked DTO extend that DTO's `RepresentationSchema` on commit via `withAdditionalFields()` while keeping untouched defaults write-free and sibling DTO schemas isolated. Custom loaders now receive canonical `Record` objects. Use `$load->fields($record)` for the current fetch. Only supply authorized data. Even an unmatched row can update a previously managed record.

## Custom relation loaders

Implement `fetch(Load $load): ?Closure` and `load(Load $load): void`. Replace row collectors with iteration over `$load->getRows()`. See the [custom loader examples](docs/query/relation-loading.md#custom-loaders).

- Remove `reserveRows()`. Return a closure from `fetch()` to read once after all parents. Return an iterable from the last callback, or call `setRows()` or `setBatches()` without returning rows. Use `return [];` or `setRows([])` for an empty result. To process each inherited batch, return `null` and move per-batch transformations into `load()`.
- Each `Load` owns its level directly (`LoadStore` and `$load->store` were removed). Call `$load->references()`, `$load->put($fields)`, `$load->putRow($row)`, `$load->putTarget(...)`, and `$load->extract($row)` directly on `$load`. Use `owner: $owner` to bind a specific parent record. Conflicting fields, mismatched owners or targets and multiple singular matches fail the read. Saved values remain local to each level.
- `LoadSql` was removed. A plain `LoaderInterface` can run `$query = $load->selection->getQuery()->related($load->getCollection())` and return `$query->fetchAll()` from the callback. Submit the resulting logical fields with `$load->put($fields)`.
- Extra collections introduced by loaders now receive the active read’s nested behavior and policy scopes, including joins created during translation.
- For a custom collection query in `AbstractLoader`, create `$query = $this->newQuery($load)`, add conditions and `return $this->fetchMany($load, $query);`. This keeps caller selections, filters, ordering, parent batches and per-owner limits. Pass the query explicitly. Move projections, ordering and paging to the relation. Replace `relationFilter()` with `query()` and call `return $this->fetchMany($load, $this->query($load->selection));` to share the same rule with joins and `EXISTS`. For custom scheduling, `configureSeparateQuery($load, $query)` binds the source and returns void. Return the callback directly from `fetch()`.
- For shared statements, bind the query or join with `$load->bindSource($source)` during preparation. Use `$load->putRow($row)` for planned columns and expressions. `$load->extract($row)` returns only logical fields. Use `$load->selectionOptions()` instead of checking `step === 0`. `AbstractLoader` provides `strategy($load, LoadStrategy::JOIN)` to default to joined loading. Implement `SqlLoaderInterface` for SQL predicates and joins.
- Replace `FOLLOWS_KEYS = true` with `implements MatchesByKey` only if the links alone determine membership. Remove false declarations. Subclasses of `AbstractSingularLoader` now opt in explicitly too. Other loaders can share an optional `protected function query(RelationRef $relation): SelectQuery` for SQL, report coverage with `setCoverage()` and implement `RecordNavigator` for in-memory reads. Call `observeSlices()` only for known underlying key slices.

## Query projections

Exposed fields can participate in predicates, ordering and scalar expressions. Map each link with `$load->bindSource($source)` and submit logical fields to its own level. The runtime builds occurrences from the resolved links. When joining a relation, register each intermediate source with `$relation->bindJoinedStep($role, $source)`.

`projection()` now describes read-only selections too. Use `$schema->assertWritable()` to check eligibility explicitly. Writable fetches and session writes enforce it automatically. Replace calls to `QueryRepresentationSchemaCompiler::compile($query, forWrite: false)` with `$query->projection()`.

Policies must grant access to every logical alias of a shared column. A restricted alias excludes that value from wildcard reads and prevents explicit reads or writes through another alias.

`HasMany` pagination now counts each child once per owner when filters or sorting join several matching rows. Sorting by a joined field uses the first matching row in the requested order. For example, a post with two matching comments can no longer occupy two pages. Custom SQL executors handling paged collections must support `DENSE_RANK()` for direct field sorts.

Move `setQueryContext()` to `$load->bindSource($source)`. Use `$load->getQuery()` and `$load->getSource()` for existing bindings. For custom SQL loaders, `executeSeparateByReferences($load, $statement)` gets the correlation source and key pairing from the mapped level. Omit the second argument for the ordinary query. Pass the result of `prepareCollectionQuery($load, $alias)` directly for a collection page. The `rightSource` and `finalize` callbacks are gone.

Writable queries capture canonical values and identities before DTO mapping and confirm them only after mapping succeeds. A DTO can no longer supply a missing fetched key. External `adopt()` still binds identity and captures a baseline without confirming external attributes.

Implement `WritableResultHandler::track($query, $schema, $rows, $observations)` for custom writable exports. This single callback replaces `ObservedWritableResultHandler::trackObserved()`. The third argument contains `list<ON\Data\Query\Result\FetchedRow>`. Each row now carries its mapped instance in `$row->object`. Drop the parallel objects argument. When constructing `FetchedRow` directly, supply `coverage: ['posts' => RelationLoadKnowledge::Full]` for a fully loaded posts relation. Provide coverage for each supplied relation, including null and empty results. The fourth argument contains the loader's logical rows and coverage slices. Replace identity overlay lookups with `$row->sources[$source->getPathKey()][$logicalField]` and `$row->relations[$path]`. See [writable export](docs/query/bound-execution.md#writable-export).

Promoting a child through `hidden()` produces a read-only projection. Writable tracking needs the parent path to identify the owner. Invalid to-many properties now fail during tracking, including on empty pages.

Writable DTO constructors may sort or reindex related objects. Keep each mapped child exactly once. Replacing, duplicating or dropping objects in a mapped relation fails the read before it can leave tracked state. Change the collection after fetching to express a write.

For custom loaders, initialize `$fetched = []` and consume `$runtime->fetchRows(false, $fetched)` to collect each fetched source before its public row is mapped. This replaces the separate `takeFetchedRows()` and `getIdentityRows()` calls. `LoadBranch::extractRow()` preserves missing columns and no longer accepts `includeMissingAsNull`. Return explicit nulls for fetched nulls. `FetchMapping::readValue()` now resolves the planned binding directly in place of `resolvePath()`.

Root `select()` and `selectTagged()` now accept logical field names as strings. Query object hydration preserves dotted aliases as literal properties. Read `as('details.rank')` as `$item->{'details.rank'}` or select an explicit `ObjectSelection` for nested output. Standalone mapper defaults are unchanged.

Structured `orders.products` reads now return one item per keyed `order_items` record, even for `select('name')` and default fields. Previously those reads collapsed repeated products unless an exposed field was selected. Offset and limit count the same items per owner. `detach($item)` uses the exact loaded row. `replace([10])` preserves repeated items for retained products. Unkeyed through collections still return distinct destinations and cannot identify an exact row.

For repeated links, pass the loaded item to `detach()`. A target ID or reference alone now requires a declared primary or unique key covered by the two endpoints. For a set of unkeyed links, declare `$links->unique(['orderId', 'productId'])` and enforce it in storage. Without that guarantee, removing an unkeyed item fails before SQL. [Replacement and page edits](docs/orm/v2.md#editing-a-to-many-projection-around-replace) also preserve the identity of each visible item.

Relation coverage now belongs to each execution. Use `RelationRef::getLoadKnowledge()` for the current query or the tracked object's relation baseline for an earlier read. The `loadKnowledge:` constructor argument and `RepresentationRelationSchema::getLoadKnowledge()` are removed. Reopened projections use the destination runtime's scopes. Keep the original query for explicit relation filters and pagination.

## Compiled representation nodes

Row-dependent relations (`MorphTo`) now compile into `ON\Data\Schema\DeferredRelationNode` (access via `RepresentationSchema::getDeferredRelation()` / `getDeferredRelations()` / `hasDeferredRelation()`), while `RelationNode` represents fixed-destination relations only (`getRelatedSchema()` is non-null and never throws). `RelationNode::hasFixedSchema()` and `RelationNode::getDeferredPaths()` are removed.

`RepresentationSchema::getNodes()` now omits implicit keys. Use `getBindings()` for all bindings, including grouped children and implicit identities. Explicitly selected keys remain in `getNodes()`.

Use `RepresentationSource::isRepresented()` in place of `isRoot()`. An intermediate item's key no longer creates implicit properties on the destination. Inspect its collection's primary key and the corresponding `FetchedRow::sources` entry. A standalone object with the same selected fields can be reused on attachment when the link needs no separate item identity.

Unchanged selections can return the same sealed schema from `projection()`, even across queries opened from that schema. Edit the query to change the selection. Direct edits to `getSelections()` still apply. A resolved `ObjectNode` now takes its named `ObjectSelection` as the first constructor argument. Use `ObjectSelection` to author groups.

DTO compilation now seals every level of a projection, including default relation fields. Create a fresh query from the projection to change its selection. Tracking a newly added child with extra fields keeps the original grouping and computed nodes intact.

Logical names, relation arrays and fluent field references are unchanged. For example, use `'tags' => ['name', 'rank' => 'position']`. Field definitions can now be passed directly in schema and group children.

| Previous explicit type | Current type |
| --- | --- |
| `FieldNode` or `FieldSelection` used to request a field | Logical name or field definition in schemas, logical name or `FieldRef` in queries |
| `RelationNode` used to request a relation | `RelationSelection` |
| `ObjectNode` used to group selections | `ObjectSelection` |
| `RepresentationFieldSchema` | `FieldNode` |
| `RepresentationRelationSchema` | `RelationNode` |
| `RepresentationExpressionSchema` | `ExpressionNode` |

The schema's `ObjectNode` contains the same resolved children as the path index. For incremental construction replace `addObject($group)` with `addSelection($group)`.

Replace `mapIntermediate()` and `attachChild()` with [per-link mapping](docs/definition-extension-guide.md#structural-links) and `put()`. The runtime assembles occurrences and registers matched records for descendants. Use `$load->getFetchMapping()->allocateColumn($query, $expression)` for auxiliary SQL expressions.

Select a logical order item field with `$products->select($products->quantity->as('units'))`. The `FieldRef` must be selected on its own relation. It cannot be used in predicates, sorts, SQL expressions or parent-level flattening. Use `getSourceRelation()` to inspect its exposure. DTO properties and groups follow the same permission rules. A row-dependent path such as `$subject->author->name` returns a `DeferredRef` for `$subject->select(...)`.

Use `ON\Data\Definition\Relation\RelationPath` in place of `Schema\RelationOrigin`. Use `getRelationPath()` on `RelationRef` and `RelationNode`. The schema level carries its incoming relation definition. When assembling a related level manually, supply `origin:` to `RepresentationSchema` instead of passing `relation:` to each `addSelection()`. Named arrays and fluent queries supply this automatically. The path's `destination` is null when a row determines the target. Structural path errors raise `RelationException`.

- `resolveStep($index, $sourceValues)` replaces `link()`. Provide the step's source row for dynamic targets. The eager `fixedLinks()` method is removed. Use `navigationPath()` for key-based traversal and `ownerKeyPairing()` for the owner's correlation keys.
- `RelationSchemaResolverInterface::getResolverFields()` replaces `RelationResolverInputs` and `isDynamic()`. The default `[]` means the link can resolve without a row. Declare all logical fields that determine the link, including any inner key used for that decision. `ResolvesRelationSchema` passes only these values to `createSchema()`. Use `$path->fixedStep()` to request a structural link without a source row.
- Collections and relations now both return a `ResolvedMember` for a known member. Use `$collection->resolveMember($name)?->member` to get the definition and `via` for the ordered links. Unknown names return `null`. A relation can also return `DeferredMember` when it needs a row. Use `ResolvesRelationMembers` for default resolution and `ResolvedMember::expose($this, $field)` in place of `new ExposedField(...)`. Writes require explicit opt-in.
- `FieldNode::getSourcePath()`, `RelationNode::getSourcePath()` and `RepresentationSource::getPath()` return lists of names relative to the iterated record. `[]` means the order item. Use `getSourceLinks()` for the actual definitions and `getRepresentedPath()` on its schema for the product path. Use the resolved `$load->link` for the current step. See [source examples](docs/orm/representation-schema.md#how-an-item-refers-to-two-records).
- `MembershipCollectionsInterface` is removed. Declare intermediate steps through `getResultRelation()`. Scopes, read policies and replacement checks derive the affected collections from that path.

Dynamic relation reads now accept [explicit destination paths](docs/query/relation-loading.md#morphto). Custom dynamic loaders using `$ref->getQuery()->forRelationTarget($ref, $target, $paths)` receive a scoped query. Use `$query->fetchTargetRows($rightFields)` to iterate pairs of logical record values and public results. Pass the right fields to request hidden alternate keys. The primary key is always available. Submit the destination with `$load->putTarget($owner, $target, $fields, $projection)`.

`LoadBranch::extractRow()` preserves absent columns as absent. Remove the `includeMissingAsNull` argument. Custom executors must return every requested resolver and correlation field, including nulls. A null input skips the reference. A missing input raises `LoadRuntimeException`.

[Object nodes](docs/orm/representation-schema.md#named-nodes) now group real fields. Existing grouped fields on writable DTOs participate in sync according to their source permissions. Keep read-only calculations in `ComputedNode`. The schema is now the root. Replace `new RepresentationSchema(new RootNode($posts, $children))` with `new RepresentationSchema($posts, $children)`. Replace `CollectionNode` with `RelationSelection` for either cardinality. Logical names and named child arrays allow `new RepresentationSchema($posts, ['title', 'tags' => ['name', 'rank' => 'position']])`.

`RepresentationSchema::getBindings()` replaces `getLeaves()` and includes object containers. Grouped values use the same paths during projection and reconciliation, including array-valued DTO properties. Reopened field aliases retain their logical source names.

M2M definitions can now [expose order item fields](docs/query/relation-loading.md#order-item-fields). Use logical names and opt into writes with `expose('position', writable: true)`. Default field visibility is unchanged.

Query projections are sealed after compilation. Edit the selection and call `projection()` again to derive another shape. Manually constructed schemas remain editable. The [node guide](docs/orm/representation-schema.md#computed-nodes) explains how to select computed values and group fields.

## Logical ORM payloads

`RecordStore::findBy()` now preserves collection insertion order across updates and rollback. Use explicit query ordering for presentation.

Use definition field names in create, update, bulk payloads, command hooks and outcome rows. For a field named publishedAt stored as published_at, use publishedAt throughout the ORM. Explicit SQL expressions still use storage columns.

Conflicting assignments to logical aliases of one column now fail before a write. Supply one value or matching values for all supplied aliases.

## Internal collections

Rebuild registry caches from Definitions. Registry format 3 stores the exact pivot endpoint. An undeclared M2M through collection is now generated. Declare it explicitly to expose it in the public registry or to supply a custom primary key, columns or additional fields. Collection implementations expose isGenerated(). Internal collection lookups include generated collections through resolveCollection().


`guilhermeaiolfi/overnight-data` is still evolving. This file is **not** a compatibility guarantee.

## V2 development branch

- Direct implementations with a fixed destination should implement `FixedTargetRelationInterface`. It extends `RelationInterface` with `getCollection()`, `getCollectionName()`, the outer key accessors and `getKeyPairing()`. Existing subclasses of `AbstractRelation` inherit this contract. `RelationDefinition` supports extensions with no fixed destination.

- Loaders and `WritableResultHandler` now exchange logical field names. Use `fields` instead of `columns` in observed slices. Submit logical keys to the store, including pivot keys.

- Use `Session::navigate()` for in-memory membership. The loader hook `RelationNavigatorInterface` is removed. Custom SQL loaders yield unknown coverage because their rules can change membership. Record index implementations must replace `followOrigin($owner, $origin)` with `followPath($owner, $links)`. Pass the ordered schemas from `$path->navigationPath()`. An empty path means unknown coverage. Built-in loaders expose only `LoaderInterface` methods. Their deferred `loadData()` callbacks are internal.

- Replace `RecordStore::atomicRead()` with `RecordStore::atomic()`. Nested store operations now have independent rollback scopes. Do not flush inside a store operation.

- Import `Record`, `RecordStore` and `ValueRef` from `ON\Data\Record`. Regenerate the Composer autoloader. Collections now expose `getUniqueKeys()` for logical fields and `getUniqueKeyColumns()` for physical columns, with the primary key first when present. Record values and indexes now use logical field names. Update `Record::get()`, `has()`, `fields()`, `primaryKeyMap()`, `ref()` and direct `RecordStore` calls. Replace `indexedColumnsOf()` with `indexedFieldsOf()` and use `fields` for store observation slices. `Session::load()` and ORM outcome rows use logical fields.

- Built-in relations expose structural links via `RelationSchemaResolverInterface`. Existing direct implementations of `RelationInterface` can opt in. See the [extension guide](docs/definition-extension-guide.md#structural-links).

Use `$session->records()` and `$session->relation($owner, $name)->attach($target)` or `detach($target)`. The public records property and the single-target shortcuts on Session were removed. Use `Plan` to add commands and `Enrich` to modify the current command in the transaction. Replace `Planning::write()` with a lookup via `primaryCommandFor()` and explicit command registration when needed. See the [hook boundaries](docs/orm/v2.md#hook-boundaries) for registry checks, rollback and nested creation.

Use `$definition->assertBuilt($context)` directly and obtain fields from the logical query instead of `CollectionFieldSource`. Removed `RuntimeDefinition`, `WriteIntent::relatedPaths()`, `RepresentationSchema::representationForKey()` and the deprecated `ObjectExportException::writableRequiresStdClass()`. Pass a key directly to `identify()` and use `writableClassNotSupported()` for unsupported export classes. Check cached composite keys for repeated physical columns before upgrade.

`DataRuntime::session()` now returns `ON\Data\ORM\Persistence\Session`. Its optional argument is a registry. Use `DataRuntime::fromDatabase($database)` with an `ON\Database\Database`, or `(new SqlRuntimeFactory())->create($pdo)`. The constructor is private. `SqlRuntimeFactory::fromDatabase()` no longer accepts a separate write executor. Move custom connections into ON\Database. See the [runtime example and limits](docs/orm/v2.md#public-runtime).

The prototype's `ORM\Record\Key` was removed. Use `ON\Data\Key` through the collection's `getKey()` method. Replace `scalar()` with `getValue()`, use `getValues()` for the logical identity. Key::getColumnValues() and the column fallback in getKeyFromRecord() were removed. Session::load() expects logical fields with canonical PHP values. For rows already converted to PHP, map storage names explicitly with Collection::mapRowFromColumns(). Unknown columns are omitted and getFieldNameByColumn() returns null for them. `RecordStore::identify()` and `find()` take a single key. See [record identity](docs/orm/v2.md#record-identity).

The legacy read executor and result mapper were removed. Use [SelectExecutor](src/Database/Query/SelectExecutor.php) with `ON\Database` for custom runtimes. The old session, `fromExecutors()`, `legacySession()`, `withValidator()` and `SqlRuntimeFactory::legacy()` have been removed. Pass an `ON\Database\ConnectionConfig` to `connect()`. Import the connection, PDO adapter, platform and dialect types from `ON\Database`. The standalone prototype `TimestampsBehavior` and `WriteSuppressed` exception were removed. Use the native Timestamps behavior for server-owned stamps. It overrides submitted creation stamps on insert, which differs from filling only absent values.

The [six built-in behaviors](docs/behaviors.md) support V2 sessions with `BuiltinBehaviors::resolver()` and no runtime provider. `SoftDeletes::restore()` and `forceDelete()` now return `bool`. For custom write behaviors, implement `ON\Data\Behavior\WriteBehavior` and register hooks for the current attempt. A write behavior with retired callbacks must register write hooks. Register observers through session hooks. Use explicit relation operations for nested patches on an existing owner. [Review the migration examples](docs/orm/v2.md#porting-existing-writes) for DTO mapping, nested inserts and default values. `flush()` returns a boolean, so callers using `FlushResult` or history still require review.

Read the [migration guide](docs/orm/v2.md) before upgrading. The V2 branch includes the six persistence changes through `1feaf464`. Use command enrichment for per-command adjustments, a before-commit hook for a veto and a committed hook for irreversible side effects. The previous journal and reverter are retired. Hooks expose the current attempt and do not retain a reversible history. Check how a logical operation maps to the final commands before porting an existing transformer. Re-run tests for authorization, generated keys, retries and post-commit effects.

Configure custom field conversions once with `ON\Data\ORM\Persistence\Session`'s `gateway:` argument. Write outcomes and the record store carry PHP values. The optional before-write row reader was removed. Register `forCollection(...)->afterDelete($handler)->returning(...$fields)` and consume `Outcome::records()` for [actual deleted records](docs/orm/v2.md#affected-records). Values use logical names and PHP types. There is no implicit UPDATE history.

Update `guilhermeaiolfi/overnight-database` to a revision containing `69c92a1` before enabling the V2 session. [Scoped bulk updates](docs/orm/v2.md#bulk-writes) on MySQL and MariaDB now verify the post-write scope during locked readback. Check that the filter is row-local and the update leaves a unique key stable. Scoped updates report `$outcome->matchedRows` even when repeating a value. Plain bulk updates on MySQL and MariaDB leave that count null when unknown and refresh matching tracked records after commit even when `$outcome->affectedRows` is zero. Review the [write guarantees and driver options](docs/orm/v2.md#updates-by-identity) before relying on affected-row counts or retrying a failed transaction.

An execution hook reading a written field through `provisionalField()` now gets the observed value even when the outcome projection omits that field. For collective updates, allow for batched reads of tracked records before publication. Declare database-generated fields and review [collective write semantics](docs/orm/v2.md#relationship-coverage-and-field-conversion) and [tenant validation](docs/behaviors.md) when migrating hooks.

Check schema diffs for custom relations. A `HasMany` with no persistence planner now contributes its declared foreign key. A derived relation that owns no physical constraint should return `[]` from `getForeignKeySpecs()`, as `FirstOfManyRelation` does. An explicit `foreignKey(false)` can suppress a shared constraint, so use it only when that suppression is intended.

Move relation `loader()` and `persistencePlanner()` settings to `metadata('query.loader', ...)` and `metadata('orm.planner', ...)`. Replace default methods on custom relation classes with [exact-class metadata](docs/definition-extension-guide.md#relation-loaders-and-planners). An explicit `null` disables fallback. Consumers now validate handlers when resolving them. Relation definitions no longer expose `getLoader()` or `getPersistencePlanner()`. The query's `RelationRef::getLoader()` still returns the runtime loader.

Regenerate both `Definitions` and `Registry` caches from the updated source definitions. Version 2 rejects version 1 payloads because their stored loader and planner overrides would otherwise be ignored. Changing only the version number loses those overrides.

For the V2 session, a successful empty `flush()` skips transaction callbacks. Use `FinishHook::Finished` for per-attempt cleanup. After successful reconciliation, one reporting hook throwing no longer suppresses the other observers. A `PostCommitException` means the database already committed. Never retry that batch. See [flush outcomes](docs/orm/v2.md#what-a-successful-flush-means).

Check the [order of explicit writes](docs/orm/v2.md#ordering-explicit-writes-in-a-flush) when combining individual edits with bulk operations or relation replacements. Planning hooks may see separate updates to the same record in a single flush. To use [parent policy coverage](docs/orm/v2.md#authorizing-a-nested-creation), keep new child DTOs under the parent relation. An explicit child create requires independent permission.

## Definition and runtime changes after `b27b9e9`

- **Writable projections after flush.** A successful `flush()` now updates matching scalar properties on other tracked objects for the same record, including changes made through an array PATCH. Code that needs the pre-flush value should capture it before flushing. Check readonly properties that map to changing fields. See [scalar values after commit](docs/orm/session-save-api.md#scalar-values-after-commit).

- **Unified runtime.** Use `DataRuntime::query()` and `session()` for both trusted code and requests. Behaviors run by default. Apply `forUser($actor)` at the request boundary, including `forUser(null)` for guests. Share runtime-only behavior registrations across derived runtimes via `DataRuntime::withBehaviors($behaviors)` (or `getBehaviors()`). See the [runtime guide](docs/runtime.md) for policies, permissions, runtime-only handlers, and validation.
- **Authorized page counts.** `SelectQuery::fetchWithCounts()` fetches a page and named counts under the same list authorization and behavior scopes.
- **Batch cleanup.** `OperationContext::$flushId` identifies one session flush across all roots. Participating handlers receive `afterFlushCommit()` even if a transformer suppresses every write.
- **Built-in behaviors.** `Timestamps`, `Blameable`, `SoftDeletes` (+ `SoftDeletePermission`), `TenantScoped`, `Slug`, and `Auditable` with `BuiltinBehaviors` standalone service wiring live in `ON\Data\Behavior`. `SoftDeletes::trashed()`, `restore()`, and `forceDelete()` accept `DataRuntime` and `CollectionInterface`. See [`docs/behaviors.md`](docs/behaviors.md) for standalone composition, offline `Definitions::build()`, relation-owned `TenantScoped` `ForeignKeySpec` enforcement, and `Slug` optional extension/polyfill checks (`composer.json` `suggest`).
- **Behavior `beforeCommit()` hook.** Registry and collection behaviors support `beforeCommit()` for transactional checks against applied writes after key resolution and prior to `WriteValidatorInterface`. Use `afterCommit()` for work that requires a successful commit.
- **Array input.** `Session::create()` and `update()` accept a record array followed by a collection or writable representation schema. [Nested input](docs/orm/session-save-api.md#array-inputs) creates children. Use explicit updates for existing rows and the relation editor for replacement.
- **Relation edits with write builders.** Pass the builder returned by `Session::create()` or `update()` as the relation owner or as a target for `attach()`, `detach()`, `set()`, and `replace()`. This also works for array inputs, so you can link separately staged creates with `$session->relation($author, 'posts')->attach($post)`. Builders are specific to the staging session and stay usable after admission until the session is cleared or the intent is superseded. Raw array targets represent primary keys.
- **Flush callbacks** now include `afterCommit` on `Session::flush()` and `FlushExecutor::flush()`. It runs after publication and before the observer. Errors at that stage propagate to the caller after the database has committed.

- **Collection policies and behaviors** can now be declared directly on [definitions](docs/definition-api.md#build-pipeline-policies-and-behaviors). Replace separate compilation with `Definitions::build($services)` and regenerate cached registries. Use the same service bindings for build and runtime. Roots in one session flush share behavior instances. Keep per-root state on the operation context. Batch callbacks run once per handler. Transport adapters can use `AccessDeniedException::isGuest()` to distinguish guests from authenticated callers.

- **Renamed UI widgets and plugin short names:** Moved editor widgets from `ON\Data\Definition\Interface\*` to `ON\Data\Definition\Widget\*` and dropped the `*Interface` suffix on concrete widgets (`Dropdown`, `Textarea`, `Toggle`, `Wysiwyg`, …; contracts are now `WidgetInterface`, `AbstractWidget`, and `WidgetTrait`). Shortened `UiDefinitionPlugin` → `UiPlugin` (replacing `interface()` / `hasInterface()` / `getInterface()` with `widget()` / `hasWidget()` / `getWidget()` and child slot `'widget'`) and `CycleCollectionPlugin` → `CyclePlugin`. Regenerate cached definitions.

- **Separated authoring (`Definitions`) and sealed runtime (`Registry`) lifecycle:** Author schemas on `Definitions` (`$definitions->collection(...)`, `->field(...)`, `->belongsTo(...)`, `->manyToMany(...)`) and compile a validated, sealed `Registry` via `$definitions->build()` (or warm-restore a cached payload via `Registry::fromArray()`). `Definitions::toArray()`/`fromArray()` (`kind: 'definitions'`, `version: 1`) and `Registry::toArray()`/`fromArray()` (`kind: 'registry'`, `version: 1`) replace `Registry::__construct()` / `Registry::all()`; regenerate legacy caches. Each node extends a standalone object-owned `DefinitionNode` backed by sparse private plain-data arrays (`Support\Dot`, `MetadataMap`, and `DefinitionNode::exportState()`/`hydrateState()` boilerplate were removed). Runtime lookups return read-only contracts (`CollectionInterface`, `FieldInterface`, `RelationInterface`, `FieldMapInterface`, `RelationMapInterface`, `DisplayInterface`, `WidgetInterface`); mutating a built node throws `SealedDefinitionException`, and passing an unbuilt collection to Query/Schema/Mapper/ORM/SQL entry points throws `UnbuiltDefinitionException`. Metadata methods are `getMetadata($key, $default = null)`, `hasMetadata($key)`, `metadata($key, $value)` (explicit `null` preserved), and `removeMetadata($key)`. `BelongsToRelation` local FK generation now runs during `Definitions::build()` (making `end()` pure navigation and order-independent). Also added `Collection::manyToMany()`, fixed 19 widget setter/getter signature mismatches, fixed `getOptions()`/`setOptions()` falsy and nullable handling, and made `UiPlugin::getDisplay()` memoize its default `RawDisplay` without mutating exported state.

- Schema builders can use `ConversionGateway::resolveStorageType()` for a field handler's default column type. Apply explicit field declarations first. Custom `DialectInterface` implementations must implement `compileStorageType()`, and custom `FieldInterface` implementations must expose `maxLength()` and `getMaxLength()`. SQLite generates `TEXT` for decimal columns to preserve exact values. Existing columns retain their declared affinity until migrated.

- **Change-set and row-effect flush pipeline:** `Session::flush()` / `FlushExecutor` now capture an immutable `ChangeSet` (`RecordSnapshot` + `ToOneRelationChange` / `ToManyRelationChange`), plan stateless `RowEffect`s (`RowTarget::record()` / `RowTarget::unique()`), compile and validate/order them through `FlushCompiler` into a `FlushPlan`, execute through `FlushAttempt` inside a flush-owned outermost transaction, and publish state updates only after commit.
- **Stateless `RelationPersistencePlannerInterface`:** Custom relation persistence planners now implement `validate(RelationInterface $relation, RelationStateInterface $state): void` and `plan(RelationInterface $relation, RelationChange $change): iterable` yielding `RowEffect` instances. Removed `onCommand()`, `PersistenceContext`, `CommandBuffer`, and `RelationPersistenceResult`.
- **`ValueRef` & `RecordSnapshot`:** `ValueRef::field()` now targets `RecordSnapshot` rather than `RecordState`. `RecordState` no longer accepts, holds, or resolves `ValueRef` values, and `RowCommand` subclasses (`InsertCommand`, `UpdateCommand`, `DeleteCommand`) are strictly concrete and immutable (rejecting `ValueRef` in their constructors; `CommandValueResolver`, `RowCommand::resolveValueRefs()`, `InsertCommand::setValues()`, `UpdateCommand::setIdentity()`/`setChanges()`, and `DeleteCommand::setIdentity()` were removed).
- **Field generation signatures.** `GenerationContext` exposes `$collection`, `$field`, `$values`, `$when`, `$arg`, and `$originalValues`. Replace `FieldGeneratorApplier::apply()` with `generate($collection, $values, $when, $existingValues, $originalValues)`. Both trailing value maps default to `[]`.
- **Root-transaction enforcement.** `FlushExecutor` throws `PersistenceException` when `TransactionalCommandExecutorInterface::isInTransaction()` returns `true`, including when a flush observer is configured. Adapters returning `null` must guarantee that `transaction()` commits at the root boundary.
- **Replaced/removed internal flush classes:** `PersistenceContext`, `CommandBuffer`, `CommandPlanner`, `FlushScheduler`, `DeferredFlushResult`, and `RelationPersistenceResult` were removed; `PersistencePlanValidator` / `PersistencePlanRuleInterface` were replaced by `FlushPlanValidator` / `ON\Data\ORM\Persistence\Validation\FlushPlanRuleInterface` (with built-in `DeletionConflictRule`, `ImmutablePrimaryKeyRule`, and `ResolvableKeyReferenceRule`, injectable into `FlushCompiler`).
- `RelationEditor` checks the edit and its relation baseline immediately. `flush()` synchronizes pending scalar edits, plans relation changes as declarative `RowEffect`s, and checks deletion conflicts, two-origin write conflicts, existing-record primary-key mutations, missing non-PK join fields, shared-column agreements, and unresolved dependency cycles. An unlink that requires nulling a non-nullable field also fails at flush. If flush fails, successfully staged edits stay pending for correction and retry.
- Removed `RelationRepresentationSynchronizer`, `Session::detach()`, and `ToManyRelationState::syncFromItems()`. Replace `$session->detach($target, $owner, $relation)` with `$session->relation($owner, $relation)->detach($target)` (or `->clear()` on nullable to-one relations).
- `ToManyRelationState` and `ToOneRelationState` use `RecordState` instances directly (`RelationMemberIdentity` and `TrackedRecordResolver` were removed). `ChangeSet::capture()` validates that all relation owners and targets belong to the session.
- Added `Session::relation($owner, $relation): RelationEditor` (`attach()`, `detach()`, `replace()`, `set()`, `clear()`, `diff(): RelationDiff`). Mutating relation properties on already-tracked DTOs no longer triggers implicit relation adds, replacements, or clears during `Session::sync()` or `Session::flush()`.
- Nested DTO relation adoption on staged writes now follows explicit lifecycle separation: `$session->create($owner, $schema)` adopts and links nested children (new or existing), whereas `$session->update($owner, $schema)` adopts nested child DTOs and links only newly created children without disturbing existing relation membership.
- `Session::identify($collection, $key)` now also accepts scalar single-field primary keys (`int|string`) alongside `Key` and key arrays.
- **Many-to-many detach baseline & multi-map `RowTarget::unique()`:** Detaching a many-to-many link on existing endpoints now skips `NEW` endpoints and reads original mapped join values via `RecordSnapshot::getOriginalValue()` (`StateException` advises loading the full record if a non-PK join key is unloaded, instead of falling back to a post-update `ValueRef` or ordering cycle). `RowTarget::unique($collection, $fields, ...$moreFields)` rejects literal `null` values and records overlapping fields across maps as automatic value agreements inherited by `RowEffect`, and `RowEffect::insert($uniqueTarget)` defaults insert values to the unique target's fields when omitted.
- `RelationStateStore::mergeManyBaseline()` and `mergeOneBaseline()` were replaced by `getOrCreateMany()` / `getOrCreateOne()`, with baseline merging moved onto `ToManyRelationState::mergeBaseline()` and `ToOneRelationState::mergeBaseline()`. `RelationPersistencePlannerInterface` now exposes `validate(RelationInterface $relation, RelationStateInterface $state): void` (removing `validateTarget()`).
- The four built-in persistence planners now write foreign keys directly from the relation's key pairs. `ForeignKeyWriter` and the corresponding planner constructor parameter were removed.
- Looking up a restored collection initializes missing or non-array `fields` and `relations` slots to empty arrays. Later additions to these collections persist in registry exports.
- Use collection definitions for active registry lookups. Registry exports from earlier versions retain their raw `views` data on round trip. Applications that called the view builder or subclassed `ViewDefinition` must migrate those uses.
- **Custom relation build hooks.** Rename `prepareForBuild()` to `generate()` and `validateForBuild()` to `validate()` on `BuildableRelationInterface` implementations and subclasses of `AbstractRelation`. Both still take `DefinitionBuildContext $context` and return `void`. The shared checks from `validateBaseRelationForBuild()` now live in `AbstractRelation::validate()`. Call `parent::validate($context)` to extend them.
- During `Definitions::build()`, a single-key `belongsTo(...)->innerKey(...)->outerKey(...)` creates a missing local field using the referenced field's type and the relation's nullability. An explicitly declared field keeps its settings. If its type differs, correct the declaration using the field names and types in the exception.
- The mapper's concrete error types can now also be caught as `MappingException`.
- Replace direct `DocblockListTargetResolver::resolve()` calls with `PhpDocListItemTypeExtractor::extract()` for PHPDoc-only lookup, or configure the gateway's `listItemTypeExtractors` for mapping and DTO queries. `PhpDocListItemTypeExtractor` is no longer included in the default extractor chain; use `#[MapCollection(ItemDto::class)]` by default or opt in via `ConversionGateway::createDefault(listItemTypeExtractors: [new MapCollectionAttributeExtractor(), new CachedListItemTypeExtractor(new PhpDocListItemTypeExtractor())])`.
- A property typed `array|stdClass` or `array|stdClass|null` now uses its declared collection item class when the input is an array. Update code that indexes the old raw rows to read properties on the item DTOs.
- Relation-state methods accept DTOs and `RecordState` instances directly.
- Rename imports and instantiations of `ConvertingCommandExecutor` to `CommandExecutor`. Commands now accept concrete values only (after `ValueRef` resolution during flush execution). Direct callers of `SqlCommandExecutor` must supply storage values and can pass a custom dialect as the second argument.
- Create one `RepresentationReader` per operation and pass objects directly to `readPath()` / `readFields()`. Missing or invalid paths in `readPath()` throw `SyncException` directly (`PathReadResult` / `PathReadStatus` and `ObjectRepresentationReader` were removed).
- To customize mapping in low-level ORM helpers, pass the gateway to synchronizer and adoption constructors, a fresh reader to `RepresentationIdentifier::attach()`, or a reader factory to `QueryResultHydrator`. `Session` handles this wiring.
- Build relation selections from refs on a single query. Visible intermediate relations participate in output alias collision checks.
- Use `Session::prepare()` and `Session::track()` for direct writable-query tracking. `Session::prepare()` returns `RepresentationSchema` directly (`WritablePreparation` and `QueryRepresentationPlan` were removed).
- Direct `QueryResultHydrator` callers now pass `SessionContext` to the constructor, before the optional reader factory. Replace `hydrate($object, $schema, $row, $identities, $context)` with `hydrate($object, $schema, $row, $rootKey)` where `$rootKey` is optional. The hydrator reads other identities from the schema and row.
- If two paths in the same projection identify the same row, their values for any shared field must agree under PHP strict comparison. An alias conflict during `Session::identify()` or writable query tracking raises an exception naming the collection, key, and field. Correct the conflicting values and retry the operation with the same session.
- Custom SQL connections and transactional command executors must implement `isInTransaction(): ?bool`. Return the adapter's actual transaction state when available, or `null` only if `transaction()` guarantees a root commit boundary rather than savepoint nesting. A transactional command executor also implements the command execution contract.
- An update whose schema contains only relations now uses the supplied owner identity. Previously it could schedule an insert for a new owner.
- `RepresentationAdoptionEngine::attach()` accepts a schema or `null` as its second argument and reads lifecycle and identity from the staged intent. `FlatIntentOp` accepts a `RepresentationIntentLifecycle` value.
- **SQL adapters.** Custom dialects implement `DialectInterface::compileDate()` for calendar-date conversion and `compileExtract()` for numeric `DatePart` extraction. For insert readback, implement `supportsLastInsertId()`, `normalizeLastInsertId()`, and `compileInsertAffectedRowsFallback()`. `compileInsert()` rejects unsupported requests for returned columns. `CommandExecutor` wraps a `TransactionalCommandExecutorInterface`.
- **Flush observers.** Pass `observer: $history` to the session or flush executor, or call `FlushExecutor::withObserver($history)`. Use `getObserver()` to retrieve the configured observer. `FlushHistory` implements `FlushObserverInterface` directly (`beginFlush()`, `recordExecutedWrite()`, `afterCommit()`, `endFlush()`); `FlushScopeInterface` and `FlushCapture` were removed.
- The consolidated representation synchronizer replaces `ScalarRepresentationSynchronizer`, `SyncConflict`, and `SyncConflictDetector`.
- **Relation selections.** Use `RelationRef::isSelected()`, `SelectQuery::hasSelectedRelations()`, and `SelectQuery::getSelectedRelations()` to inspect selected refs. Pass field names, expressions, or `RelationRef` objects as variadic arguments to `RelationRef::select()`. Custom loaders implement `SqlLoaderInterface::correlate(RelationRef): SelectQuery`. `SelectionTag` and `SelectQuery::require()` were removed. Loaders declare required fields through `LoadBranch::requireFields()`.
- **Query conditions.** `ConditionTag` is a backed enum with `USER`, `CORRELATION`, and `IDENTITY` cases. Conditional row commands resolve their field sources by collection. The per-condition field source API was removed.
- **Direct unique-target flushing.** `FlushCompiler` no longer cross-binds `RowTarget::unique()` effects onto tracked `RecordSnapshot` handles or uses `ValueRefEquivalence` union-find (`ValueRefEquivalence` was removed). `RowTarget::unique()` writes execute directly by unique tuple (still coalescing identical concrete or exact-`ValueRef` tuples); manage first-class pivot records directly through `RecordState`.
- **Flush staging.** `RepresentationSyncer` stages field and baseline updates for `FlushExecutor` to publish after the transaction commits. `SessionContext::checkpoint()` was removed.
- **Atomic intent admission.** If any staged intent fails admission during `sync()` without an object or during `flush()`, the whole batch stays pending. If persistence fails after admission, the admitted writes stay tracked for retry. Failed relation editor construction also preserves the staged owner's intent.
- **Definition map encapsulation.** `Collection::$fields`, `Collection::$relations`, and `M2MRelation::$through` are now `protected`. Replace direct property access with `getFields()` / `getRelations()` (or `getField()` / `hasField()` / `getRelation()` / `hasRelation()`) and `M2MRelation::getThrough()` / `hasThrough()`.
- **Collection query scopes.** Added `ON\Data\Query\Scope` (`Scope`, `ScopeSet`, `ScopeContext`), `DataRuntime::$scopes` / `withScopes()`, `SelectQuery::withoutScope()` / `getScopeContext()` / `getScopeConditions()`, `Join::getScopeConditions()` / `preserveParentWhenScoped()` / `effectiveType()`, `RecursiveScopeException`, compilation-wide SQL join aliases, and implicit `SEPARATE_QUERY` fallback in `HasOneLoader` for unpinned `RelationRef::where()`.
- **Flush plan transforms, write receipts, lifecycle hooks, and persistence cleanup.** Added `FlushDraft` and `FlushPlanTransformerInterface` invoked inside `FlushCompiler::compile()` after bucket merging and no-op elimination and before agreement resolution, ordering, and validation; unified `PlannedWrite`, `CollectedEffect`, and `RecordPersistencePlanner` into `RowEffect` (`$removesRecord`, `valueAgreements`, immutable builders `withValue`, `withValues`, `where`, `toUpdate`, `field`, `withRemovesRecord`, `withValueAgreements`, `RowTarget::collection()`); moved `@internal` engine classes (`RowCommand`, `ConditionalRowCommand`, `FlushWriteOrderer`, `FlushAttempt`) into `ON\Data\ORM\Persistence\Internal` and collapsed `AffectedRowsValidator` onto `RowCommand::assertAffectedRows()` (`FlushChange::fromCommand()` / `FlushChange::fromExecutedWrite()` replace `FlushCapture`, `FlushObserverInterface` absorbs `FlushScopeInterface`); added immutable `ExecutedWrite` receipts on `FlushResult`; added optional `beforeCommit` callbacks inside flush transactions alongside synchronous `SessionContext::isFlushPending()` re-entrancy guards and SQL savepoint support inside `PdoConnection::transaction()` (while keeping `Session::flush()` / `FlushExecutor::flush()` outermost-only).

## What documentation means

Docs describe **how the code works today**, so you can use and debug it.

They are **not**:

- a support contract
- a stability or “safe to depend on” list
- a promise that examples or type names will stay the same

Anything under `ON\Data\` may move, rename, or change behavior. `@internal` markers, if present, are optional hints only; their absence does not mean a type is stable.

Typical integration paths people start from today: `SqlRuntimeFactory` / `DataRuntime`, `SelectQuery`, and `Session`. That is convenience for orientation, **not** a supported public surface.

## Expectation

There is no promise that application code will keep working across releases without changes.

- Types under `ON\Data\` may move, rename, or change behavior.
- Documented examples may change when the code changes.
- Version tags may include breaking changes when correcting design or closing gaps — including what look like minor or patch bumps.
- Pin an exact version or a very narrow constraint and treat upgrades as deliberate work.

```bash
composer require guilhermeaiolfi/overnight-data:1.1.1
```

## Version tags

Git tags use the `vMAJOR.MINOR.PATCH` form (for example `v1.1.1`) so releases are identifiable. The numbers communicate rough scope of change when useful; they are **not** a SemVer contract for this package today.

## How to upgrade

1. Read [`CHANGELOG.md`](CHANGELOG.md) for the releases you are crossing.
2. Diff against your pin and update call sites.
3. Run your test suite and static analysis after upgrading.

### Database runtime

The built-in Cycle Database adapter has been replaced by direct SQL compilation and PDO. Replace imports from `ON\Data\Database\Cycle` with `ON\Data\Database\SqlRuntimeFactory` and `ON\Data\Database\ConnectionConfig`. Construct the config from a PDO DSN with optional credentials, PDO options, and a table prefix.

```php
use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\SqlRuntimeFactory;

$factory = new SqlRuntimeFactory();
$runtime = $factory->connect(new ConnectionConfig('sqlite:/path/to/app.sqlite'));
// If you already have a configured PDO:
$runtime = $factory->create($pdo);
```

For PostgreSQL schema selection, use schema-qualified collection tables or configure `search_path` on the PDO connection before calling `create()`. Custom query functions can still call `platform()->nativeDriver()`. The PDO adapter now returns the PDO handle there.

SQLite 3.35+ connections use `INSERT ... RETURNING` by default. Applications that previously read values after an AFTER INSERT trigger can set `insertReturning: false` in `ConnectionConfig` to keep the follow-up read by key.

If your application still uses Cycle for its own database access, retain its Composer dependency and supply an ON\Data `ConnectionInterface` implementation to reuse that connection for compiled SQL. `CyclePlugin` still provides definition metadata for external Cycle ORM tools.

### Other recent breaks

- For custom relation loaders, migrate parser nodes, collectors and `continueWith()` callbacks to the [two-method loader contract](#custom-relation-loaders).
- `ON\Data\ORM\Persistence\RecordFlusher` was removed; use `Session::flush()` or `FlushExecutor::flush()`.
- `Session::flush()` now applies staged `update()` / `create()` intents, including schema overlays, without requiring an explicit `sync()` first. Calls that previously staged writes and then flushed without writing now persist them. `sync()` without an object also consumes staged intents. Unresolved intents fail instead of being ignored.
- `Session::flush()` / `FlushExecutor` require `TransactionalCommandExecutorInterface`. Plain `CommandExecutorInterface` implementations are rejected with `NonTransactionalFlushException`.
- Field and relation `widget()` / `display()` moved to `UiPlugin` via `extend(UiPlugin::class)` / `getPlugin()`.
- Collection `entity()` / `repository()` / `mapper()` / `scope()` moved to `CyclePlugin`.
- Field `comment()` is gone; use `description()`.

## Reporting issues

If a release breaks something that the docs still describe as current behavior, open a GitHub issue with the versions you upgraded from and to. That helps fix docs or code; it is not a claim that the old behavior was guaranteed.

### ORM tracking internals

`RecordHistory`, `RecordState::getRevision()`, `RecordState::getHistory()`, `RepresentationFieldStateItem`, and `RepresentationRelationStateItem` have been removed. Code that builds state for `Session::adopt()` should call `RepresentationState::fromRecords($schema, $recordsBySourceKey)`. Use the empty source key for the root record and schema source keys for flat related records. Use `hasBaseline()` and `getBaseline()` to inspect a field baseline by its representation path.

`RepresentationAdoptionEngine` handles staged creates and updates. `QueryResultHydrator` handles writable query results. It shares record binding with `Session::identify()` so both paths recognize an existing record by the same key.
