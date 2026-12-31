# Relation Loading

Relation loading is configured through cached `RelationRef` branches. Pass a `RelationRef` to `SelectQuery::select()` to include nested relation results, or configure the ref before fetching. Root scalar expressions and relation refs can share one `select()` call.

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

`RelationRef::select(...)` mirrors root `SelectQuery::select()` for that relation level (own fields, aliases, star/`all()`, and child relation refs). String names such as `select('id', 'title')` are the short form for identity-aliased direct fields and replace that level's scalar projection.

Scalar/`all()` selections at a level clear that level's default visible fields (same rule as root). Selecting only child relations keeps the level's default scalars. Traversing `$u->posts->author->select(...)` without selecting on `posts` leaves `posts` as a visible unloaded intermediate container.

Nested flat related fields (for example `$u->posts->author->name->as('authorName')` inside `$u->posts->select(...)`) compile into the nested `RepresentationSchema` with a relative `sourcePath`. **Non-field expressions** in nested `select()` (for example `x()->concat($u->posts->title, '!')->as('bang')`) work with JOIN or SEPARATE; they must be aliased. On both JOIN and SEPARATE loads, the runtime joins that related table into the level query (or reuses a loaded to-one child destination) and projects the value onto the nested payload under the alias — without creating a nested relation container unless that relation is also selected/loaded.

A filter on a nested relation affects that selection alone. For example, if `$u->company->where(...)` excludes Acme, the nested `company` is `null` while `$u->company->name->as('companyName')` still returns `'Acme'` when the parent query can see it. Collection scopes still apply.

Flat fields and private computation inputs can reuse a loaded to-one path only when every step is free of filters and pagination. Otherwise the parent query reads the value independently, which may require another join. A custom loader without a bound query source cannot supply that independent value and the fetch raises `RelationLoaderException`.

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

### Order item fields

An explicit through collection with a primary key can expose logical fields. Suppose `order_items` has key `(orderId, productId, slot)` and two rows for order 1 and product 10. The quantities are 2 and 5.

```php
$orders->manyToMany('products', 'products')->innerKey('id')->outerKey('id')
    ->through('order_items')->innerKey('orderId')->outerKey('productId')
    ->expose('quantity');

$products = $query->products;
$products->select('name', $products->quantity->as('units'),
    $products->manufacturer->name->as('manufacturerName'));
```

```json
{"products":[
    {"name":"Keyboard","units":2,"manufacturerName":"Acme"},
    {"name":"Keyboard","units":5,"manufacturerName":"Acme"}
]}
```

`select('name')` returns both items too. `offset(1)->limit(1)` selects slot 2. SQL joins can multiply a single keyed item, so the loader collapses those duplicate rows before counting page positions. A through collection without a primary key provides only distinct products per owner. It cannot expose fields or identify an exact row for detach.

The default selection includes only visible product fields. `quantity` and `field('quantity')` resolve to the same `FieldRef` on this branch. Use the reference in selections, predicates, sorting and scalar SQL expressions. For example, `$products->where($products->quantity->gt(2))->orderBy($products->quantity->desc())` filters and orders each owner's list. A predicate on the order query filters owners through a join. An order item can only match when its product is visible under the active scopes. An item expression such as `x()->add($products->quantity, 1)->as('next')` is evaluated separately for each link. Keep the exposed field inside the product selection. A grouped aggregate cannot describe an individual item. Exposed names must be unambiguous. The order item read policy applies to selected fields. Identity and join keys cannot be exposed for writing.

On a writable read, editing `name` changes the shared product. Use `expose('quantity', writable: true)` to allow changes to the selected order item under its normal write policies. Removing a loaded item or calling `$session->relation($order, 'products')->detach($item)` uses its exact key, including on a filtered page. The item must belong to that order. [Replacing the product set](../orm/session.md#editing-a-to-many-projection-around-replace) with `replace([10])` retains existing items for product 10.

A product ID alone cannot distinguish two slots. `detach(10)` requires the endpoint fields to cover a declared primary or unique key of the through collection. This also supports unkeyed collections with a unique endpoint pair. Without a unique pair or a loaded item key, exact removal fails before SQL. The projection does not supply attributes for new links. If a new link has no matching object, reconciliation reports `UnrepresentableMember`.

See [the compiled paths](../orm/representation-schema.md#how-an-item-refers-to-two-records) for nested selections, flat aliases and optional groups.

### Independent aliases

A relation alias cannot hide another member of its parent, including fields exposed on that relation. For example, if `products` exposes `quantity`, choose a different alias for `products.manufacturer`.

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
starting with a letter or underscore. Query-originated aliased relations cannot
be used in a writable projection because multiple result branches can represent
different subsets of the same relationship. Fetch schemas containing aliased
relations or flat fields sourced through an alias are read-only and cannot be
passed to a write session. A manually constructed `RepresentationSchema` may
still rename a single relation output key (for example `'details' => new
RelationSelection('profile', ['bio'])`) for writes, while mapping the same
relation definition more than once on the same level is rejected by
`assertWritable()`.

## Load Options

The public configuration API on `RelationRef` is:

- `select(...)`
- `reselect(...)`
- `selection(...)`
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

`select(...)`, `reselect(...)`, `load()`, `where(...)`, `orderBy(...)`, `limit(...)`, `offset(...)`, and strategy helpers select/load the relation. `visible(...)` and `hidden()` control result shape for configured paths and intermediate traversal.

`load()` selects the relation with default public fields and the loader's default strategy. It does not change fields, conditions, sorts, strategy, or visibility.

`select('id', 'title')` (and other variadic string, same-path `FieldRef`, `SelectionInterface`, or `selection(...)` wrapper inputs) clears the default star on the first explicit call and appends on subsequent calls, matching root `SelectQuery::select()`. Use `reselect(...)` to replace the relation's selections while keeping its filters, ordering, pagination, and load strategy.

`where(...)` and `orderBy(...)` configure the relation query. Built-in loaders apply these options to separate-query relation loading. Joined relation loading rejects explicit relation-level conditions and ordering (`->join()->where(...)`) because those options can change root row filtering or row order in surprising ways; for `HasOne` and `BelongsTo`, adding `where(...)` without pinning `->join()` automatically falls back to `SEPARATE_QUERY`. Collection-level `Scope`s, by contrast, apply inside the generated `LEFT JOIN ... ON` clause so parent rows remain visible (`null` when the target is filtered out) without losing single-query loading.

`limit(...)` and `offset(...)` are relation-local, not global root query pagination. Built-in `HasMany` separate-query loading applies them per parent row by ranking matching children inside each parent partition. `limit(...)` requires an integer `>= 1`; `offset(...)` requires an integer `>= 0`.

Built-in `HasMany` limit/offset also requires deterministic selection-level `orderBy(...)`. If no selection order is configured, the loader rejects the relation because per-parent ranking would be ambiguous. The loader appends any missing target primary-key fields as stable tie breakers.

Built-in many-to-many separate loads also page per parent. Each keyed through row takes one position. For an unkeyed through collection each distinct target takes one position. The first sorted SQL row determines that position. Missing target primary-key fields followed by through key fields break ties.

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

Built-in `HasMany` and many-to-many loads share per-owner pagination in separate-query mode. A child that matches several joined rows takes one position. For example, sorting posts by comment date puts each post at its first matching date in the requested order. Two keyed links to the same post still take two positions.

Example:

```php
$users->posts
    ->select('id', 'title')
    ->orderBy($users->posts->createdAt->desc())
    ->limit(3);
```

Each user gets up to three distinct posts.

For direct field sorts, `DENSE_RANK()` gives all SQL copies of an item the same position. The loader folds those copies during attachment. For a joined sort or expression, values can vary across copies. An inner `ROW_NUMBER()` picks the first row of each item before the outer window numbers the page. Both plans keep the owner filter inside the windowed query and reuse the plan across owner batches. `RelationRef::hasPagination()` includes an explicit `offset(0)`, which still marks the selection as partial.

Built-in `M2M` loading and correlated subqueries both start from the target and require a matching through row. A missing or scoped-out target leaves the owner with an empty list in a separate load. Flat joins start from the owner and preserve it with left joins when the relation is nullable or either collection is scoped. The first `Load` represents the order item. Its `getNext()` level represents the product. Each uses the oriented definition returned by `getRelation()`. Both retain the public `getSelection()` for filters, aliases and ordering. The product loader participates even when the item loader mapped the same statement for both levels.

The output processor follows the ordered items to their shared destinations. Each keyed item keeps its own fields and expression values. Only requested fields appear in the output.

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

### Custom loaders

`fetch(Load $load): ?Closure` prepares the read before any SQL runs. Return a closure for work that needs the parent records. Each closure receives the same `Load` extension contract (wrapping internal `LoadBranch`/`RelationLoadBranch` runtime plumbing without exposing it) and can return the next closure. The engine calls `load(Load $load): void` once per ready batch, even when empty.

#### Customizing a collection query

Extend `AbstractLoader` to customize a separate query and keep the caller's selection. For example, this loader reads only published posts.

```php
final class PublishedPosts extends AbstractLoader
{
    public function fetch(Load $load): ?Closure
    {
        $posts = $this->newQuery($load);
        $posts->where($posts->published->eq(true));

        return $this->fetchMany($load, $posts);
    }
}
```

`newQuery()` returns a real `SelectQuery` with the current executor, conversions, services and nested scopes. When a loader introduces another collection during a read, its nested behavior and policy scopes are resolved on first use and shared for that read. This includes joins built during SQL translation. `fetchMany()` registers the query for projection planning and returns the callback. The caller can still ask for just the latest post per user and include its author.

```php
$posts = $users->posts;
$posts->select($posts->title->as('headline'))->author->select('name');
$posts->where($posts->id->lt(30))->orderBy($posts->id->desc())->limit(1);
```

The framework selects the requested fields and hidden keys, applies both filters, batches parent keys and pages per owner. The inherited `load()` submits the mapped rows. Set the public projection, ordering and per-owner limits on the relation. The select list of the loader's query belongs to the projection planner. See the [published posts test](../../tests/Query/LoadRuntimeLifecycleTest.php). For an unchanged query, pass `$this->newQuery($load)` as the second argument. A `limit(1)` on a batched query would select one post across all users. The helper rejects query-level paging, ordering, projections, grouping and `having()`. To choose your own query shape and execute it yourself, use the row API below.

#### Sharing a rule with joins and EXISTS

A condition in `fetch()` affects that read alone. To make the same rule available when someone filters users by a post field or asks whether a published post exists, put it in `query()` and use it explicitly in `fetch()`.

```php
final class PublishedPosts extends AbstractLoader
{
    protected function query(RelationRef $relation): SelectQuery
    {
        $posts = $this->newQuery($relation);

        return $posts->where($posts->published->eq(true));
    }

    public function fetch(Load $load): ?Closure
    {
        return $this->fetchMany($load, $this->query($load->getSelection()));
    }
}
```

`query()` is optional. Return a fresh query for each use. `fetchMany()` works on a copy and never calls `query()` for you. `AbstractSingularLoader::fetch()` uses the shared rule for separate reads and delegates joined reads to `join()`.

For a single link, `correlate()` adds the owner keys to a copy of the query. `join()` rebinds direct predicates into `ON`, preserving unmatched owners on a nullable relation. A required relation normally uses an inner join. Set `nullable(true)` when an absent match should leave the parent in the result. For additional joins, traversal or different scope exclusions, implement `join()` yourself. The default rejects these cases because they cannot be copied into a single `ON` clause.

#### Supplying your own rows

Implement `LoaderInterface` directly when you want to choose every field or read a file or service. For example, a catalog can return the logical fields required by the caller.

```php
public function fetch(Load $load): ?Closure
{
    return function (Load $load): iterable {
        $ids = $load->getReferences();

        return $ids === [] ? [] : $this->catalog->items($ids, $load->getRequiredFieldNames());
    };
}

public function load(Load $load): void
{
    foreach ($load->getRows() as $fields) {
        $load->put($fields);
    }
}
```

A file loader can read once for 201 owners, even if they arrive in batches of 100, 100 and 1. Returning a closure from `fetch()` waits for all three batches. Return rows directly from the last callback, including `[]` for no matches. Alternatively, call `$load->setRows($rows)` or `$load->setBatches($batches)` and return nothing. Combining the two forms in one read is an error. Supply batches during `fetch()` or its callbacks. During `load()`, use `setRows()` to transform the current batch for descendants.

A plain `LoaderInterface` can also run a `SelectQuery` directly. For example, replace `fetch()` above with this method for a posts table keyed by `userId`. Keep the same `load()` loop. The query inherits the current executor, services, conversions and nested scopes.

```php
public function fetch(Load $load): ?Closure
{
    return static function (Load $load): array {
        $ids = $load->getReferences();
        if ($ids === []) {
            return [];
        }
        $posts = $load->getSelection()->getQuery()->related($load->getCollection());

        return $posts->where(x()->in($posts->userId, $ids))->fetchAll();
    };
}
```

`related()` creates a fresh query. It carries the execution context. The relation's selected columns, filters and ordering are applied separately. This loader chooses the fields, filters and order of its own read. Include the identity, matching keys and any fields required by the selection and descendants. Submit logical field names to `put()`. A child can issue another query using the resulting records. See the [direct query and nested author test](../../tests/Query/LoadRuntimeLifecycleTest.php).

#### Sharing a statement

When the framework should add required columns, expressions or joined descendants to a statement, call `bindSource()` during `fetch()`. After all loaders have prepared their sources, `FetchMapping` fills in the select list, including hidden keys. Filters and sorting are a separate step. `applySeparateQueryOptions()` rebinds those expressions to the new source. The built-in loaders also restrict the query to the current parent keys and handle pagination per owner. For a joined loader extending `AbstractLoader` with a supported `join()`, bind the relation on the parent query and return `null`. The inherited `load()` reads the mapped columns from each batch.

```php
public function fetch(Load $load): ?Closure
{
    $load->bindSource($load->getQueryRelation());

    return null;
}
```

Returning `null` also works when `fetch()` already supplied rows. Only rows inherit. The nearest supplied input wins, including an empty iterable. A loader can transform a batch in `load()` and call `setRows()` to pass the transformed rows to its children. Siblings keep the original input. Each one-shot batch is buffered once in iteration order, even when keys repeat.

Use `save()`, `has()` and `get()` for execution-local scratch state on the current `Load` handle. Access owner records through `$load->getOwners()`, distinct owner key values through `$load->getReferences(?array $fields = null)` (single-field keys yield scalars; composite keys yield associative maps; explicit `[]` returns `[]`), request owner columns during planning with `$load->requireOwnerFields($fields)`, and check whether the parent has a mapped SQL source with `$load->canJoin()`. Handles are execution-scoped: once the fetch finishes or fails, retained handles are closed and reject further calls with `LoadRuntimeException` (`clone $load` throws `LogicException`). Submit declared logical fields in canonical PHP. A fragment needs an identity. Supply `owner: $owner` from `$load->getOwners()` when there is no structural pairing. Declared links are checked on attachment.

The loader resolves row-dependent links with `$load->resolve($owner)`. A destination group runs with its own fields, scopes and policies. Returning several rows for a singular owner fails. Only matched records supply references to descendants.

Report coverage for an owner even when the list is empty. Omit the owner to set a branch default. An undeclared custom result has `Unknown` coverage. A later structural step can narrow coverage for an owner whose items pass through that step. `Full` means all matches for the relation. Filters, paging, and restricted scopes cap that claim at `Partial`.

`SqlLoaderInterface` adds `join()` for SQL expressions and `correlate()` for related queries. `AbstractLoader` supplies single-link helpers for key-based membership and the optional shared `query()` above. A fetch-only rule without either guarantee rejects SQL predicates. A custom loader can override them independently.

For example, `posts` can include every post matching `userId`, while `featuredPosts` includes only an editor's picks. Implement `MatchesByKeyInterface` only for the first case. This enables key-based navigation, inverse inference on a single unrestricted link and the ordinary completeness default. A loader that truncates results must report reduced coverage. See [custom loaders and navigation](../../tests/ORM/Relation/SessionRelationMetadataTest.php) and [SQL descendants of custom rows](../../tests/Query/LoadRuntimeLifecycleTest.php).

To share a separate query, call `$load->bindSource($query)` during preparation. The callback can capture `$query` or retrieve it with `$load->getQuery()` and return `$query->fetchAll()` after applying the owner filter. To read two levels from one statement, [bind each source](../definition-extension-guide.md#structural-links) to its own level. Use `hasSource()` to check for an existing binding and `getSource()` to retrieve the query or join.

`AbstractLoader::load()` calls `$load->putRow($row)` for each planned row. This preserves expressions, flat columns and private keys for writable results, and skips absent optional joins. A separate result must supply a complete identity when the collection has a primary key. `$load->extract($row)` returns only declared logical fields for custom transformations. Use `$load->allocateColumn($expression)` for a loader-only expression after calling `bindSource()` during planning. Without a bound parent source, SQL descendants default to separate loading. An explicit unsupported join fails.

## Batch size and separate-query correlation

HasMany, M2M, and FirstOfMany default to `SEPARATE_QUERY`. After the parent/root batch is fetched, the loader correlates children with parent key values:

- simple keys become one `IN (...)` predicate over the parent key set;
- composite keys become an `OR` of per-parent `AND` key comparisons.

Built-in loaders chunk that parent-key set (default **100**, Doctrine-style) so a large parent page does not produce a single oversized `IN` / `OR` statement. Each chunk replaces the `ConditionTag::CORRELATION` predicate on the relation query; user `where()` conditions stay tagged `USER` and are untouched. Results merge into the same relation nodes.

Practical guidance:

- Prefer `join()` for shallow to-one or small to-many loads when the loader accepts JOIN for that relation and option set.
- Keep parent `fetchAll()` batches bounded when using separate-query HasMany/M2M/FirstOfMany (page roots); chunking bounds SQL size, not PHP memory for the full parent set.
- Nested separate-query branches multiply round-trips (one continuation query per loaded branch level per key chunk, not one query per parent row).
- Override batch size by providing a custom `AbstractLoader` subclass that overrides `getSeparateQueryBatchSize()` (built-in loaders are final; no public RelationRef knob yet).

## Path vs fetch (assemble)

A public selection may span several [structural links](../definition-extension-guide.md#structural-links). Each link gets a `Load` in the existing branch tree. The schema determines the public path. For instance, `orders.products` contains products even though a private level first matches order items. Flat related fields such as `authorName` from `posts.author` stay on the parent path without adding a nested `author`.

`FetchMapping` maps schema bindings and fields requested through `LoadBranch::requireFields()` (internal runtime plumbing; loader authors use `Load::requireFields()` / `Load::requireOwnerFields()`) to compact SQL aliases (`c0`, `c1`, ...). Each branch reads its columns from a shared row using [compiled array paths](../mapper-runtime-guide.md#compiling-repeated-array-paths). The plan uses literal destination segments so a logical field named `c0` can coexist with a projection stored under the SQL alias `c0`. Expressions that vary by item have a separate plan. Public aliases such as `line.units` use the [nested output rules](bound-execution.md#dotted-aliases).

`$load->getColumns()` lists logical fields and their SQL aliases. `$load->extract($row)` and `$load->putRow($row)` require every planned branch column and check joined identity (`FetchColumns::extract()` returns only the logical fields supplied by a sparse row). A missing column differs from an explicit null. The loader still correlates records and folds repeated links. Private identities stay off the public result. See [attachment and assembly](../orm/representation-schema.md#attachment).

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

## Reporting which related rows were loaded

A loader can supply several fragments of one keyed row through `put()` or `putRow()`. Use `$load->extract($row)` for a single input row. `$record->getFields()` includes earlier fragments in the same branch. Loaders authorize rows, match owners and report coverage. Query builds representations from the matches, including the keyed links that distinguish repeated items.

Unmatched rows stay local to the loader branch. Neither a writable query nor `Session::loadRelation()` inserts them into the session or refreshes an existing record with their values. Use `Session::load($collection, $row)` explicitly to register a separate confirmed row. Only the loader's explicit slice coverage can establish complete membership.

When publishing a writable read or `Session::loadRelation()`, the session translates non-`Unknown` relation coverage into `RecordStore` key slices through `RelationPath::navigationPath()`. A full empty result records an observed absence. A partial result preserves earlier complete knowledge. M2M links keep their own records, with both references separate from target identity.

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

Within one branch the loader groups references by destination and ordered key pairing, deduplicates keys and reads batches of up to 100 distinct keys using the nested scope context. Each destination contributes its own visible fields. With an active read operation, the runtime checks the resolved destination with the parent context, applies nested behavior and policy scopes, and limits public output to readable fields. Hidden keys used for matching stay private. Composite keys follow the target primary key order. A null discriminator or null reference component produces a null subject. A missing or scoped-out target also produces null. An omitted input column, unmapped type or unregistered or unkeyed destination fails the fetch.

For a runtime mapping, subclass `MorphToRelation`, override `protected function targetName(int|string $type): ?string` and register `MorphToLoader::class` through `query.loader` on the extension. Only return collection names authorized by the mapping. The method runs once per distinct referenced type within a branch fetch. Build and restore do not look up target types. See the [SQLite tests](../../tests/Query/MorphToTest.php).

Other [row-dependent definitions](../definition-extension-guide.md#structural-links) can register the same loader. Return one singular link from the declared inner keys in order to a keyed collection. Each distinct tuple of non-null scalar resolver values selects a link once per branch fetch. The destination fields can be a unique alternate key. Two types pointing to the same collection by `id` and by `code` use separate batches. Multiple records matching one reference raise `RelationLoaderException`.

To narrow the result, select logical paths relative to the destination.

```php
$subject = $query->subject;
$subject->select($subject->author->company->country->name);
// Equivalent shorthand
$subject->select('author.company.country.name');
```

The fluent chain produces a `DeferredRef` until a row identifies the destination. The destination then resolves each segment using ordinary member lookup. Each encountered destination must support the requested paths. Missing members raise a `RelationLoaderException` identifying the failing path and collection. Each intermediate object contains only the selected fields and branches. The compiler defers the suffix at a dynamic step and binds it again under the resolved destination's own permissions and scopes. Reopening the read schema retains the paths. A new fetch resolves its own destinations.

The dynamic step uses separate, read-only batches. Descendants use their ordinary loading strategies. Per-type overrides, joins on the dynamic step, correlation, filters, sorting, pagination and writable projections through that step are unsupported.
