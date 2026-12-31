# Query Model

`ON\Data\Query` provides a database-independent read-query model centered on `SelectQuery`.

It models intent only. SQL translation, backend-specific semantics, and execution strategy stay outside the core query model.

## Constructing a query

Use the helper for an unbound query:

```php
use function ON\Data\Query\query;
use function ON\Data\Query\x;

$u = query($users);

$u
    ->select($u->id, $u->name)
    ->where(x()->eq($u->active, true));
```

You can also pass a callback. Its return value is ignored.

```php
$u = query($users, fn ($query) => $query->select($query->id));
```

## Query-owned references

`SelectQuery` owns query-scoped references:

- `$query->field('id')` or `$query->id` returns a cached root `FieldRef`.
- `$query->relation('posts')` or `$query->posts` returns a cached root `RelationRef`.
- `$query->posts->title` returns a related `FieldRef`.
- `$query->posts->author` returns a nested `RelationRef`.

References are cached per query and per path. Two different queries over the same definition do not share `FieldRef` or `RelationRef` objects.

## Selecting values

Use `$query->select('id', 'title')` for logical fields on the current source. Each name resolves through `field()`, so plain reads keep their direct execution path. `select()` appends consistently on both root queries and `RelationRef`s, clearing the default star on the first explicit non-bare-relation request. Use `reselect(...)` when you want to replace that level's selections while preserving filters, joins, ordering, pagination, and relation constraints.

Other supported selections include:

- `ValueExpressionInterface`
- `AliasedExpression`
- `SelectQuery`
- `StarExpression`
- `SelectionInterface` (including `Computed`, `ObjectSelection`, `RelationSelection`, and custom selections returning 0..N nodes)
- `Selection` wrappers created via `$query->selection(...)` / `$relation->selection(...)` for per-item `->as(...)`, `->tag(...)`, and `->meta(...)`
- `RelationRef` — marks that relation branch for nested loading (not a flat SQL column)

```php
$u->select(
    'id',
    new FullName(),
    $u->selection(new FullName(' - '))->as('display')->tag('profile'),
    $u->selection('email', 'phone')->tag('contact'),
    $u->posts,
    $u->profile->select('avatar'),
    $postCountQuery,
);
```

Reusing the same expression instance with the same alias and destination produces one item. Its tags combine, and later metadata wins for shared keys. This works within one request and across calls. Using that alias for a different expression or destination rejects the whole edit and preserves the previous selection.

For direct list edits, pass immutable `SelectionItem` instances to `getSelections()->add(...$items)` or `replace(...$items)`. The fluent methods above handle field names, expressions, and application selections directly.

The editable `SelectionList` owns the order, tags, and metadata at each query level. `select()` and `reselect()` call `SelectionInterface::resolve()` once per request. Each output becomes an independent item. Copies share bound, source-independent nodes and rebind query expressions through `SelectionExpressionInterface::rebind()`. Application selections only implement `resolve()`.

A star stays one item while you edit the list. Its candidate fields come from the built collection's visible fields. When a schema needs those fields, the star binds them once per definition and shares the nodes with query copies. Every authorized read filters those candidates for the current user. Selecting `email` explicitly alongside `*` still requires permission for `email`. When both contribute the same field, it appears once at its first position.

Custom selections return an ordered list of nodes from the supplied `SelectionContext` factories. Build fresh bindings in each context. To share one computed output across tags, reuse the same computation instance. Independent instances targeting the same path conflict if both survive tag removal, including inside a group.

A bare `$u->posts` is equivalent to `$u->posts->load()` (all visible related fields) and retains the default root field selection. Passing an explicit solo relation `SelectionInterface` (such as `$posts->select(new AuthorSummary())`) clears default root fields and selects only that relation. An explicit selection producing zero outputs (or removing the last tagged selection) preserves matching rows as empty shapes (`[]`) without widening to `*`.

A presentation group keeps its meaning inside a relation and when a schema is reopened. A relation alias cannot take over an existing group. Detached projections can combine fields, computations and empty groups on a collection without a primary key.

Selecting `$u->company->name` adds `name` to the nested `company` relation. Use `$u->company->name->as('companyName')` to place it on the root. See [dotted aliases and result shapes](bound-execution.md#dotted-aliases).

Scalar expressions become flat selections. A direct `SelectQuery` is normalized to a `SubqueryExpression`.

Use `all()` for a source-wide selection:

```php
$posts->select($posts->all());
```

`star()` remains as the backward-compatible alias for the same selection expression.

## Result export

By default, bound queries return arrays. Object export is opt-in through `to(...)`. Bound execution starts from `DataRuntime` (for example via `SqlRuntimeFactory`):

```php
$rows = $runtime->query($users)->fetchAll();
// list<array<string, mixed>>

$row = $runtime->query($users)->fetchOne();
// array<string, mixed>|null

foreach ($runtime->query($users)->iterate() as $row) {
    // array<string, mixed>
}

$u = $runtime->query($users);

$objects = $u
    ->select($u->id, $u->name)
    ->to(stdClass::class)
    ->fetchAll();
// list<stdClass>
```

Read-only public-property class export:

```php
final class UserRow
{
    public int $id;
    public string $name;
}

$u = $runtime->query($users);

$rows = $u
    ->select($u->id, $u->name)
    ->to(UserRow::class)
    ->fetchAll();
// list<UserRow>
```

Public-property class export requirements:

- `stdClass` is supported.
- User-defined public-property classes are supported for read-only export.
- Public result keys must match public properties (or constructor/promoted parameters via the mapper).
- Nested typed object properties may be materialized into their declared classes when supported.
- Array relation/list properties annotated with `#[MapCollection(stdClass::class)]` (or another item class, or using opt-in `PhpDocListItemTypeExtractor`) receive arrays of those items; bare `array` properties keep nested arrays.
- Writable export supports `stdClass` and concrete mutable public-property classes (not readonly). Selection aliases are the schema-path contract: DTO properties / `MapFrom` must match those keys; avoid `MapTo` renaming them for sync reads.

Read-only object export supports lazy iteration through `to(...)->iterate()`. `writable(...)->iterate()` is intentionally unsupported.

Writable export tracks query provenance in a `Session` on the same object instance returned to the caller:

```php
$session = new Session($commandExecutor);

$u = $runtime->query($users);

$user = $u
    ->select($u->id, $u->company->name->as('name'))
    ->to(UserRow::class) // or stdClass::class
    ->writable($session)
    ->fetchOne();
```

See [`bound-execution.md`](./bound-execution.md) for the full result-mode table and execution boundaries.

## Targeted results and default root fields

A `SelectQuery` with `to(...)` and no explicit `select()` selects the root collection's default scalar fields. The default applies only to the root collection; it does not auto-load relations.

Explicit `select(...)` disables default root field selection:

```php
$u = $runtime->query($users);

$rows = $u
    ->select($u->id, $u->name)
    ->to(UserRow::class)
    ->fetchAll();
```

Writable queries fetch omitted primary keys privately. The session uses those keys to identify the records behind the result.

When a low-level SQL query selects both public values and a hidden `*`, the compiler gives each declared source column its own private SQL alias. For a collection, this includes hidden field definitions. Physical columns absent from the definition are outside that expansion. A derived source uses its named output columns.

Relation loading remains explicit through `RelationRef` branches. Prefer including them in `select()`:

```php
$u = $runtime->query($users);

$users = $u
    ->select(
        $u->id,
        $u->name,
        $u->posts->select('id', 'title'),
    )
    ->to(stdClass::class)
    ->fetchAll();
```

Configuring the ref before `select()` is equivalent. Do not introduce `with()` or `EntityQuery`.

## Named expressions

Query-local aliases are registered only after an aliased expression is successfully selected.

```php
$u->select($u->name->upper()->as('title'));

$u->get('title');
```

`get()` returns the underlying expression, not an alias-reference node.

## Joins and sources

`SelectQuery::join()` creates a neutral `Join` node:

```php
$company = $u->join($companies, name: 'company');
$company->on(x()->eq($u->companyId, $company->id));
```

`FieldRef` always belongs to a `QuerySourceInterface`, so root fields, joined fields, and relation-owned fields all expose their real source.

## Derived sources

`SelectQuery::as()` returns a `DerivedSelectQuery` wrapper for use in another query.
It does not mutate the inner `SelectQuery`, which remains available for building and
compiling the subquery:

```php
$ranked = $inner->as('ranked_posts');

$query = query($ranked)
    ->select($ranked->all())
    ->where($ranked->field('__rank')->eq(1));
// same as: ->where($ranked->__rank->eq(1));
```

Omitting the alias is allowed; the backend assigns a stable internal alias. Derived sources expose projected columns via `field()` and `all()` (and the same magic UX as roots: `$ranked->__rank` routes to `field('__rank')`). They do not expose relation loading — `$ranked->posts` fails unless `posts` is a projected selection key.

## Copying and source identity

Query copies preserve source ownership by rebinding expressions through an internal, immutable `SourceMap`. A source is identified by its object identity, not by its definition name or path: two queries over `users` are different sources.

`SelectQuery::copy()` is the product-facing deep remount (`rebind(SourceMap::empty())`). `rebind(SourceMap)` is the same cascade with outer anchors (loaders, correlation, transplants). Owned topology remounts: joins, relation shells, and nested queries held by the AST (EXISTS, scalar subqueries, subquery `IN`). An input derived `FROM` `DerivedSelectQuery` is shared by reference, not deep-copied.

Explicit map pairs are anchors. Under an anchored query or parent, unmapped `RelationRef` descendants resolve to the same-named cached relation on that counterpart (`relation($name)`). Only sources with no anchored ancestor remain unchanged. The map does not invent relations from field-path strings; structural resolve walks already-owned parent links.

## Counting matching rows

Use `SelectQuery::count()` when you need the number of matching root rows (or groups) for the current filters:

```php
$total = $users
    ->where(x()->exists($users->relatedQuery($users->posts)))
    ->count();
```

Count copies the query, normalizes that copy for scalar execution (clears order/limit/offset, result class, writable tracking, and relation **load** selection), and keeps joins already on the live query. The receiver is not mutated. `count()` answers the live query’s root/group cardinality, not a privately scrubbed reshape.

- Ungrouped collection roots with a single-column primary key use `COUNT(DISTINCT pk)`.
- Composite primary keys are deduplicated via a derived `SELECT 1 … GROUP BY` all PK columns, then outer `COUNT(*)`.
- `GROUP BY` / `HAVING` wrap a `SELECT 1` grouped subquery and count remaining groups.
- Ungrouped queries without a usable root primary key throw `CountRequiresRootIdentityException` (no silent `COUNT(*)` fallback).

There is no executor-specific count API. Bound executors must translate ordinary aggregate expressions and derived `FROM` selects the same way they would for a hand-built query.

## Collection scopes

`Scope`, `ScopeSet`, and `ScopeContext` (under `ON\Data\Query\Scope`) register collection-level read predicates once on `DataRuntime` / `SqlRuntimeFactory` and evaluate them lazily against every matching `SelectQuery` and `Join` source during SQL compilation:

```php
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;

$scopes = ScopeSet::empty()
    ->with($posts, new Scope('scope.soft_delete', fn (FieldSourceInterface $s) => x()->isNull($s->field('deletedAt'))))
    ->with($posts, new Scope('policy.tenant', fn (FieldSourceInterface $s) => x()->eq($s->field('tenantId'), 1), required: true));

$runtime = (new SqlRuntimeFactory())->create($pdo, scopes: $scopes);
$rows = $runtime->query($posts)->withoutScope('scope.soft_delete')->fetchAll();
```

- Exclusions use PR #79 dot-namespaced tag patterns (`withoutScope('scope.soft_delete')`, `withoutScope('scope.*')`), inherit across `related()`, `copy()`, and nested subqueries, and never disable `required: true` scopes.
- Inspect active scope predicates on a root query or join without mutating caller `where()` / `on()` lists via `getScopeConditions()` / `getScopeContext()`.
- Recursive scope expansion throws `RecursiveScopeException`. Custom `QueryExecutorInterface` implementations are responsible for applying `SelectQuery::getScopeContext()` / `getScopeConditions()` if they bypass `SelectTranslator`.

## Inspecting the model

Use getters to inspect the built query:

- `getCollection()`
- `getSelections()`
- `getRelationRefs()` / `getSelectedRelations()` / `hasSelectedRelations()`
- `getConditions()` / `getConditionList()` — tagged WHERE list (`USER`, `CORRELATION`, `IDENTITY`)
- `getGroups()`
- `getHavingConditions()`
- `getSorts()`
- `getJoins()`
- `getLimit()`
- `getOffset()`

## Boundaries

- The query model is database-independent.
- Query objects may be relation-aware, but relation-specific join rules stay inside relation loaders.
- Built-in loaders own whether a relation branch uses joins or separate queries during structured loading.
- The SQL compiler delegates engine-specific syntax to its dialect.
