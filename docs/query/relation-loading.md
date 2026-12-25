# Relation Loading

Relation loading is configured through cached `RelationRef` branches. Pass a `RelationRef` to `SelectQuery::select()` to include nested relation results, or configure the ref before fetching. Root scalar expressions and relation refs can share one `select()` call. Fetch destinations vs result paths are read steps R2 and R8 in [`../read-write.md`](../read-write.md).

## Selecting Relations

Any relation configuration that loads data marks that cached relation ref as selected. A bare `$u->posts` inside `select()` calls `load()` (all visible fields):

```php
$u->select($u->id, $u->name, $u->posts);

$u->select(
    $u->id,
    $u->posts->select('id', 'title'),
);

$u->posts->select(
    $u->posts->id,
    $u->posts->title->as('headline'),
);

$users->posts->load();

$users->posts->select('id', 'title');

$users->posts->where(x()->eq($users->posts->published, true));

$users->posts->separate();

$u->posts
    ->select('id', 'title')
    ->where(x()->eq($u->posts->published, true))
    ->orderBy($u->posts->createdAt->desc())
    ->separate();

$u->profile
    ->select('avatar')
    ->join();
```

`RelationRef::select(...)` mirrors root `SelectQuery::select()` for that relation level (own fields, aliases, star/`all()`, and child relation refs). String names such as `select('id', 'title')` are the short form for identity-aliased direct fields and replace that level's scalar projection. The former `fields()` helper was removed.

Scalar/`all()` selections at a level clear that level's default visible fields (same rule as root). Selecting only child relations keeps the level's default scalars. Traversing `$u->posts->author->select(...)` without selecting on `posts` leaves `posts` as a visible unloaded intermediate container.

Nested flat related fields (for example `$u->posts->author->name->as('authorName')` inside `$u->posts->select(...)`) compile into the nested `RepresentationSchema` with a relative `sourcePath`. **Non-field expressions** in nested `select()` (for example `x()->concat($u->posts->title, '!')->as('bang')`) work with JOIN or SEPARATE; they must be aliased. On both JOIN and SEPARATE loads, the runtime joins that related table into the level query (or reuses a loaded to-one child destination) and projects the value onto the nested payload under the alias — without creating a nested relation container unless that relation is also selected/loaded.

Nested traversal works through dynamic relation refs:

```php
$u->posts->author->select('id', 'name');
```

That automatically registers missing ancestors. In this example:

- `posts` becomes a visible structural container;
- `author` becomes the loaded terminal relation.

Root scalars and relations can be selected together, or configured separately:

```php
$u->select($u->id, $u->name, $u->posts->select('title'));

// equivalent:
$u->posts->select('title');
$u->select($u->id, $u->name);
```

Relation-only `select($u->posts)` keeps default root fields.

### Membership fields

An explicit pivot collection with a primary key can expose a logical field for selection. The default is read-only. Grant write access separately for each field that may be edited on a tracked result.

```php
$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
    ->through('post_tags')->innerKey('postId')->outerKey('tagId')
    ->expose('position', writable: true)
    ->expose('addedAt');

$query->tags->select('name', 'position', 'addedAt');
```

Use the same property syntax to alias an exposed field in a selection.

```php
$tags = $query->tags;
$tags->select($tags->name, $tags->position->as('rank'));
```

Both `$tags->position` and `$tags->field('position')` return the same `FieldRef`. Its `getSourceRelation()` identifies the definition that exposes the field. The alias changes the output name only. The exposed reference selects a logical field on the membership. It does not provide a SQL expression for filtering or ordering the target.

The default selection still returns only visible target fields. An exposed name must be unambiguous on the target. Membership keys, primary keys and their column aliases cannot be exposed for writing. Read policies on the pivot govern its selected fields. Normal write policies and behaviors still apply.

Selecting a membership field makes each pivot identity a separate list item, even for repeated targets under one owner. Pagination uses that identity before counting items. Each item shares the target record and retains its own membership values. Editing a writable position updates that pivot, editing the name updates the shared tag, and adding or removing links remains the relation planner's responsibility. This mapping does not supply attributes for newly attached links.

Removing a loaded item from the list or passing it to `$session->relation($post, 'tags')->detach($item)` identifies its exact membership. Passing the tag ID alone cannot distinguish repeated memberships. A target replacement such as `replace([10])` retains the loaded memberships for tag 10, including separate positions. If a new link has no matching item to display, reconciliation reports `UnrepresentableMember`. Reload the projection to read the new membership values.

Grouping is optional. Give the object any output name. The following selection yields an item like `{"name":"PHP","membership":{"position":1}}`. The same object can include fields from the shared target.

```php
$query->tags->select('name', new ON\Data\Schema\ObjectSelection('membership', 'position'));
```

On a writable object projection, `$post->tags[0]->membership->position` edits the membership only when the definition allows writes. See [named nodes](../orm/representation-schema.md#named-nodes) for the equivalent schema.

### Independent aliases

Use the second argument to `relation()` to load a definition under a separate
result name. Each alias can select its own fields, filters, and pagination.

```php
$latest = $users->relation('posts', as: 'latestPosts');
$latest->select('title')->orderBy($latest->createdAt->desc())->limit(3);

$drafts = $users->relation('posts', as: 'draftPosts');
$drafts->select('title')->where($drafts->published->eq(false));

$rows = $users->select($users->id)->fetchAll();
```

Aliases are available at every level of a read query. Choose a unique name
starting with a letter or underscore. Aliased relations cannot be used in a
writable projection because multiple result branches can represent different
subsets of the same relationship. Fetch schemas containing aliased relations or
flat fields sourced through an alias are read-only and cannot be passed to a
write session.

## Load Options

The public configuration API on `RelationRef` is:

- `select(...)`
- `load()`
- `visible(bool $visible = true)`
- `hidden()`
- `where(ConditionInterface ...$conditions)`
- `orderBy(Sort ...$sorts)`
- `limit(int $limit)`
- `offset(int $offset)`
- `strategy(?LoadStrategy $strategy)`
- `join()`
- `separate()`

`select(...)`, `load()`, `where(...)`, `orderBy(...)`, `limit(...)`, `offset(...)`, and strategy helpers select/load the relation. `visible(...)` and `hidden()` control result shape for configured paths and intermediate traversal.

`load()` selects the relation with default public fields and the loader's default strategy. It does not change fields, conditions, sorts, strategy, or visibility.

`select('id', 'title')` (and other variadic string / same-path `FieldRef` inputs) restricts public relation fields to the listed field names (identity aliases).

`where(...)` and `orderBy(...)` configure the relation query. Built-in loaders apply these options to separate-query relation loading. Joined relation loading rejects explicit relation-level conditions and ordering (`->join()->where(...)`) because those options can change root row filtering or row order in surprising ways; for `HasOne` and `BelongsTo`, adding `where(...)` without pinning `->join()` automatically falls back to `SEPARATE_QUERY`. Collection-level `Scope`s, by contrast, apply inside the generated `LEFT JOIN ... ON` clause so parent rows remain visible (`null` when the target is filtered out) without losing single-query loading.

`limit(...)` and `offset(...)` are relation-local, not global root query pagination. Built-in `HasMany` separate-query loading applies them per parent row by ranking matching children inside each parent partition. `limit(...)` requires an integer `>= 1`; `offset(...)` requires an integer `>= 0`.

Built-in `HasMany` limit/offset also requires deterministic selection-level `orderBy(...)`. If no selection order is configured, the loader rejects the relation because per-parent ranking would be ambiguous. The loader appends any missing target primary-key fields as stable tie breakers.

Built-in many-to-many separate loads also page per parent. Each target takes one page position. If the sort joins multiple rows for a target, its first row in the requested order determines that position. Missing target primary-key fields break ties and provide the default order when no sort is supplied.

`strategy(null)` clears an explicit strategy override and falls back to the loader default. `join()` and `separate()` are convenience wrappers for `strategy(LoadStrategy::JOIN)` and `strategy(LoadStrategy::SEPARATE_QUERY)`. Repeated strategy calls on the same cached ref use the latest call.

## Visible and Hidden Branches

Each selected path segment has two result-shape flags:

- `load`: expose that relation's own fields
- `visible`: keep that relation as a public nested container

Defaults for traversed intermediate segments are:

- `load = false`
- `visible = true`

Hidden intermediate segments promote their visible descendants to the nearest visible ancestor. If the hidden segment is plural, promoted descendants stay plural.

A hidden terminal relation is rejected.

## Field Restriction Rules

`select(...)` accepts variadic arguments:

- field names as strings;
- `FieldRef` objects from that relation path (or descendant paths) on the same root query;
- `AliasedExpression` / other `ValueExpressionInterface` expressions, `StarExpression`, and child `RelationRef`s.

The current rules are intentionally strict:

- calling `select()` with no arguments is rejected;
- field names cannot be blank;
- unknown field names are rejected;
- `FieldRef` values from another query or non-descendant path are rejected;
- repeated own-field names are deduplicated in stable order.

Because relation refs are cached mutable branch proxies, repeated calls configure the same branch. Conditions and sorts append in call order; field lists are replaced by the latest `select(...)` call; strategy uses the latest call.

## Result Shapes

Built-in structured relation loading currently projects:

- `BelongsTo`: nested record or `null`
- `HasOne`: nested record or `null`
- `HasMany`: list of nested records or `[]`
- `FirstOfMany`: nested record or `null`
- `M2M`: list of target records or `[]`

When a loaded relation does not specify `select(...)` field names, the public projection uses that relation collection's visible fields.

Built-in `FirstOfMany` loading is separate-query-only. JOIN loading is intentionally unsupported because the loader must choose one ordered child per parent without changing root row shape. The relation definition must provide deterministic `orderBy` metadata; the loader appends any missing target primary-key fields as stable tie breakers. SQL backends with the modeled window-expression and derived-source APIs load it by ranking children with `ROW_NUMBER() OVER (PARTITION BY child relation keys ORDER BY definition order, primary key tie breakers)` and filtering the derived source to rank `1`.

`FirstOfMany` has a built-in query loader and no built-in write planner. This derived view declares no physical foreign key. Mutate the underlying has-many or child collection. See [relation overrides](../definition-extension-guide.md#relation-loaders-and-planners) for custom loaders and planners.

Built-in `HasMany` limit/offset is also separate-query-only. JOIN loading with relation-level `limit(...)` or `offset(...)` is intentionally unsupported. Supported SQL backends load limited `HasMany` branches by wrapping the relation query in a derived source, adding `ROW_NUMBER() OVER (PARTITION BY child relation keys ORDER BY selection order, primary key tie breakers)`, and filtering that rank in the outer query.

Example:

```php
$users->posts
    ->select('id', 'title')
    ->orderBy($users->posts->createdAt->desc())
    ->limit(3);
```

That means "top 3 posts per user", not "top 3 posts total".

Built-in `M2M` loading joins the through table inside the separate target query. The loader binds the join to the relation definition with `$readMembership = $runtime->mapIntermediate($branch, $relation->getDefinition(), $throughSource)`. `FetchMapping` assigns SQL aliases to the fields of each source independently. It selects the owner correlation fields and adds identity and link fields when the session observes the record or the projection uses the membership. Selecting a field several times reuses its SQL column.

The collector calls `$readMembership($row)` to read logical pivot values and record observations when enabled. The loader correlates the owner and attaches the shared tag, preserving a separate occurrence when the caller selects membership fields. Only the requested fields appear in the output.

## Execution Model

Built-in loaders currently default to:

- `BelongsToLoader`: `JOIN`
- `HasOneLoader`: `JOIN`
- `HasManyLoader`: `SEPARATE_QUERY`
- `FirstOfManyLoader`: `SEPARATE_QUERY`
- `M2MLoader`: `SEPARATE_QUERY`

The acquisition strategy is loader-owned. A relation selection may override the strategy, but relation selection still controls result shape while strategy changes SQL acquisition. Unsupported strategy/option combinations are rejected by the loader.

`fetchAll()` and `fetchOne()` support structured relation loading. `iterate()` does not.

For `fetchOne()` with a custom joined to-many branch in the root SQL query, the runtime first selects one SQL row to identify the root, then fetches all matching joined rows for that root before assembly. The follow-up query uses the complete root primary key and removes limit/offset so all children are available. Other query conditions remain in effect.

In a custom loader, use `load()` to configure query context (`$runtime->setQueryContext()`), row collection (`$runtime->collectWith($branch, ...)` accepting any `RowCollectorInterface` or closure — e.g. `KeyPairCollector` for standard FK matching), and required fields (`requireFields()`). Joined attachment is derived automatically whenever a branch shares its parent's query. Register deferred work with `$runtime->continueWith($branch, $this->loadData(...))`. The callback runs once after the parent rows are ingested and before the runtime visits the branch's descendants. It can call `$runtime->execute($branch, $query, $collector)` (for one or many queries, with an optional per-query collector override) or `$runtime->ingest($branch, $rows, $collector)` for non-SQL sources. Registration of `continueWith()` is optional for joined branches. Dynamic loaders may omit `setQueryContext()` when they register `continueWith()`, populating any descendant-requested fields (`$branch->getRequiredFieldNames()`) on stored or attached `ResultRecord`s; descendants whose default strategy is `JOIN` automatically fall back to `SEPARATE_QUERY` under a query-less parent, while an explicit `->join()` override is rejected with `RelationLoaderException`.

## Batch size and separate-query correlation

HasMany, M2M, and FirstOfMany default to `SEPARATE_QUERY`. After the parent/root batch is fetched, the loader correlates children with parent key values:

- simple keys become one `IN (...)` predicate over the parent key set;
- composite keys become an `OR` of per-parent `AND` key comparisons.

Built-in loaders chunk that parent-key set (default **100**, Doctrine-style) so a large parent page does not produce a single oversized `IN` / `OR` statement. Each chunk replaces the `ConditionTag::CORRELATION` predicate on the relation query; user `where()` conditions stay tagged `USER` and are untouched. Results merge into the same relation nodes.

Practical guidance:

- Prefer `join()` for shallow to-one or small to-many loads when the loader accepts JOIN for that relation and option set.
- Keep parent `fetchAll()` batches bounded when using separate-query HasMany/M2M/FirstOfMany (page roots); chunking bounds SQL size, not PHP memory for the full parent set.
- Nested separate-query branches multiply round-trips (one continuation query per loaded branch level per key chunk, not one query per parent row).
- Override batch size by providing a custom `AbstractLoader` subclass that overrides `separateQueryBatchSize()` (built-in loaders are final; no public RelationRef knob yet).

## Path vs fetch (assemble)

Structured loads separate **fetch destinations** (`LoadBranch` tree — one per attached relation) from **path** (where values land on the result). Flat related fields (for example `authorName` from `posts.author`) stay on the parent path; they do not invent an `author` attach unless that relation is also loaded.

Assembly uses `RepresentationSchema::getPublicScalarPaths()` to name public scalar fields. Writable assembly also builds an identity overlay for `track()`. `FetchMapping` maps schema paths and fields requested through `LoadBranch::requireFields()` to SQL column aliases (`c0`, `c1`, ...). Read-only queries without selected relations use the executor's public rows directly. See [`orm/representation-schema.md`](../orm/representation-schema.md).

## Architecture Guardrails

- The registry must not know relation-specific loading behavior.
- Generic query and runtime code may contain relation-aware plumbing, but not relation-specific join rules.
- Relation loaders own relation-specific query construction details.
- Relations remain class-based and pluggable.
- The SQL compiler handles engine-specific syntax through its dialect.
- The data layer must remain useful without the optional ORM.

## Relation source identity during copies

Each cached relation branch is its own query source. When a query is copied, relation-owned conditions and sorts are rebound through the same `SourceMap` as the rest of the graph. Explicit pairs are anchors; under an anchored query or parent, descendant branches resolve to the same-named cached relations on that counterpart. Only branches whose owning query/ancestor chain is not anchored remain unchanged. Copying does not invent branches from path strings alone—structural resolve uses parent links and `relation($name)`.

## Current Limits

- Structured loading is not the same as arbitrary related-field projection in flat scalar selections.
- Structured loading for built-in `FirstOfMany` is implemented as separate-query loading. JOIN loading is intentionally unsupported, deterministic relation-level `orderBy` metadata is required, and supported SQL backends use windowed ranking internally.
- Structured loading for built-in `HasMany` supports relation-level `limit(...)` and `offset(...)` only in separate-query mode, applies them per parent, and requires deterministic selection-level `orderBy(...)`.
- Built-in `HasMany` and `M2M` use separate queries for structured loads. Flat related-field selections can still use SQL joins.
- Relation-level `where` and `orderBy` are supported for separate-query loading first (`HasOne` and `BelongsTo` auto-fall back to `SEPARATE_QUERY` when `where()` is used without pinning `->join()`), while explicit `->join()` continues to reject relation-level conditions and ordering.
- Collection scopes (`ON\Data\Query\Scope`) are applied on `SelectQuery` and `Join` sources during compilation. Loader-generated joins widen to `LEFT JOIN` when an active scope can hide members of that relation. This propagates to nested joins. `RelationPath::membershipCollections()` includes intermediate collections such as the M2M pivot.
- Flat related FieldRefs and aliased non-field expressions in nested `select()` work with JOIN or SEPARATE. JOIN allows same-level field selections (including aliases) and default own-field projection.
- Separate-query correlation uses `IN` (simple keys) or per-parent `OR`/`AND` (composite keys), chunked by parent-key batch (default 100); see [Batch size and separate-query correlation](#batch-size-and-separate-query-correlation).
- Writable query export records relation membership completeness as Full (unqualified load) or Partial (relation `where` / `limit` / `offset`, or an active restricting collection `Scope` on the relation's target or membership collections). Only Full collections may remove absent members on Session sync.
- Future relation branch configuration should stay loader-owned and branch-local rather than moving relation-specific rules into the registry or generic runtime.

## Many-to-many links

The loader follows the owner-to-pivot and pivot-to-target schemas for batched reads, joins and correlated subqueries. The pivot keeps its own identity when observed by a session. ORM navigation and writes use the same logical field pairs, independently of the presence or order of DDL foreign key specifications.

For set-valued writes with a separate pivot ID, declare a unique key over the pair of endpoint keys and enforce it in the database. This lets replacement keep an existing link and its extra fields when inserting the requested set.

## Observations for writable results

Loaders report logical fields to `LoadRuntime::observeRow()` and the ordered logical key fields to `observeSlice()`. M2M reports pivot identities and both references separately from target identities. A full empty slice records an observed absence for that owner. A partial slice cannot erase a previously known complete membership. The session receives observations after all branches succeed. The selected order and paths belong to the projection, outside the shared records.

## MorphTo

A comment can refer to a post or a video. Define each possible collection normally. The source stores the type and the target primary key.

```php
use ON\Data\Definition\Relation\MorphToRelation;

$comments->relation('subject', MorphToRelation::class)
	->discriminator('kind')
	->innerKey('subjectId')
	->targets(['post' => 'posts', 'video' => 'videos']);

$query->select($query->id, $query->subject);
$rows = $query->fetchAll();
```

The loader groups references by destination, deduplicates keys and reads batches of up to 100 distinct keys using the nested scope context. Each destination contributes its own visible fields. With an active read operation, the runtime checks the resolved destination with the parent context, applies nested behavior and policy scopes, and limits public output to readable fields. Hidden primary keys used for matching stay private. Composite keys follow the target primary key order. A null discriminator or incomplete reference produces a null subject. A missing or scoped-out target also produces null. An unmapped type or an unregistered or unkeyed destination fails the fetch.

For a runtime mapping, subclass `MorphToRelation`, override `protected function targetName(int|string $type): ?string` and register `MorphToLoader::class` through `query.loader` on the extension. Only return collection names authorized by the mapping. The method runs once per distinct referenced type within a branch fetch. Build and restore do not look up target types. See the [SQLite tests](../../tests/Query/MorphToTest.php).

To narrow the result, select logical paths relative to the destination.

```php
$subject = $query->subject;
$subject->select($subject->author->company->country->name);
// Equivalent shorthand
$subject->select('author.company.country.name');
```

The fluent chain produces a `DeferredRef` until a row identifies the destination. The destination then resolves each segment using ordinary member lookup. Each encountered destination must support the requested paths. Missing members raise a `RelationLoaderException` identifying the failing path and collection. Each intermediate object contains only the selected fields and branches. The compiler defers the suffix at a dynamic step and binds it again under the resolved destination's own permissions and scopes. Reopening the read schema retains the paths. A new fetch resolves its own destinations.

The dynamic step uses separate, read-only batches. Descendants use their ordinary loading strategies. Per-type overrides, joins on the dynamic step, correlation, filters, sorting, pagination and writable projections through that step are unsupported.
