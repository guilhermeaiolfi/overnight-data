<?php

declare(strict_types=1);

namespace ON\Data\Query;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use ON\Data\Database\Exception\QueryNotExecutableException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldMap;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\MapBuilder;
use ON\Data\Mapper\Mapper\ArrayMapperOptions;
use ON\Data\Mapper\MapperManager;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\ReadOperation;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\ObjectExportException;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationQueryException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Exception\UnknownQueryExpressionException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\RecordLiteral;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\SqlLoaderInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Result\ObjectExportClassValidator;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\WritableQuerySessionInterface;
use ON\Data\Query\Schema\ProjectionAliases;
use ON\Data\Query\Schema\QueryRepresentationSchemaCompiler;
use ON\Data\Query\Schema\SchemaQueryBuilder;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Selection\Selection;
use ON\Data\Query\Selection\SelectionList;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\Tag\ConditionTaggableTrait;
use ON\Data\Query\Tag\SelectionTaggableTrait;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SelectionInterface;
use ON\Data\Schema\ValueNodeInterface;
use ON\Data\Support\ServiceResolverInterface;
use ON\Database\Query\Tag\TagSet;
use RuntimeException;
use stdClass;
use Throwable;
use UnitEnum;
use WeakMap;

final class SelectQuery implements QuerySourceInterface
{
	use CollectionMembersTrait;
	use ConditionTaggableTrait;
	use SelectionTaggableTrait;

	/**
	 * @var list<Join>
	 */
	private array $joins = [];

	private ?StarExpression $star = null;

	private readonly SelectionList $selections;

	private readonly ConditionList $conditions;
	private ?RelationRef $correlation = null;
	/** @var list<ConditionInterface> */
	private array $correlationConditions = [];

	/**
	 * @var list<ValueExpressionInterface>
	 */
	private array $groups = [];

	/**
	 * @var list<ConditionInterface>
	 */
	private array $havingConditions = [];

	/**
	 * @var list<Sort>
	 */
	private array $sorts = [];

	private ?int $limit = null;

	private ?int $offset = null;

	private ?StarExpression $sourceStar = null;

	private ?string $resultClass = null;

	private ?WritableQuerySessionInterface $writableSession = null;

	private ?RepresentationSchema $fetchSchema = null;

	private ScopeContext $scopeContext;

	private readonly ?ServiceResolverInterface $services;

	public function __construct(
		private readonly CollectionInterface|DerivedSelectQuery $source,
		private ?QueryExecutorInterface $executor = null,
		private readonly ?ConversionGateway $gateway = null,
		?ScopeContext $scopeContext = null,
		private ?Execution $execution = null,
		private readonly ?UnitEnum $permission = null,
		?ServiceResolverInterface $services = null,
	) {
		if ($source instanceof CollectionInterface) {
			$source->assertBuilt('SelectQuery');
		}

		$this->services = $services ?? $execution?->services;
		$this->selections = new SelectionList();
		$this->selections->setDefault($this->all());
		$this->conditions = new ConditionList();
		$this->scopeContext = $scopeContext
			?? ($source instanceof DerivedSelectQuery ? $source->getInnerQuery()->getScopeContext() : ScopeContext::empty());
	}

	/**
	 * Reopen the shape of a {@see RepresentationSchema} as a fresh query.
	 * Filters, ordering, pagination, and load strategies are execution options.
	 * Partial relations require a query template with their original constraints.
	 */
	public static function fromSchema(
		RepresentationSchema $schema,
		?QueryExecutorInterface $executor = null,
		?ConversionGateway $gateway = null,
		?ScopeContext $scopeContext = null,
		?Execution $execution = null,
		?UnitEnum $permission = null,
	): self {
		return SchemaQueryBuilder::build($schema, $executor, $gateway, $scopeContext, $execution, $permission);
	}

	public function getScopeContext(): ScopeContext
	{
		return $this->scopeContext;
	}

	/** @internal */
	public function resolveLoader(RelationRef $relation, ?RelationInterface $role = null): LoaderInterface
	{
		return LoaderResolver::resolve($relation, $this->services, $role);
	}

	private function requiresOperation(): bool
	{
		return $this->execution !== null && ($this->permission !== null || $this->isDerivedSource() || $this->execution->appliesTo($this->getCollection()->getRegistry()));
	}

	private function execute(Action $action, ?Key $key, Closure $fetch): mixed
	{
		assert($this->execution !== null);
		$access = new ReadOperation($this->execution);
		$query = $this->projectionSource()->rebind(SourceMap::inspecting($access->field(...), $access->query(...)));

		return $access->run($query, $action, $key, $this->permission, function (ScopeContext $scopes, array $parts) use ($query, $fetch) {
			foreach ($parts as $part) {
				if ($part !== $query && $part->scopeContext->getScopes() === $query->scopeContext->getScopes()) {
					$part->scopeContext = new ScopeContext($scopes->getScopes(), $part->scopeContext->getExcludedPatterns());
				}
			}
			$query->scopeContext = $scopes;
			$query->execution = null;
			$result = $fetch($query);
			$this->fetchSchema = $query->fetchSchema;

			return $result;
		});
	}

	/** @internal Detached filter snapshot, including access to referenced fields and relations. */
	public function snapshotFilter(?ScopeContext $scope = null, ?Execution $execution = null): self
	{
		$query = $this->copyForCount();
		if ($scope !== null) {
			$query->scopeContext = $scope->mergeWith($query->scopeContext, preserveRoot: true);
		}
		$query->execution = $execution ?? $query->execution;

		return $query->requiresOperation()
			? $query->execute(Action::List, null, static fn (self $prepared): self => $prepared)
			: $query;
	}

	/**
	 * Execute a known-key load under the same read operation as fetchOne().
	 *
	 * @internal
	 * @param list<scalar> $tuple
	 * @return array{members: list<Record>, coverage: RelationCoverage, records: iterable<Record>, slices: array}
	 */
	public function fetchRelationByKey(
		string $name,
		array $tuple,
		?Key $ownerKey = null,
	): array {
		$query = $this->copyForCount();
		$relation = $query->relation($name)->separate();
		$relation->getSelections()->clear();
		$relation->select($relation->all());

		$fields = $relation->getRelationPath()->ownerKeyPairing()->getLeftFields();
		if (count($fields) !== count($tuple) || ! array_is_list($tuple)) {
			throw new InvalidArgumentException('Expected the complete, ordered relation key.');
		}

		$collection = $query->getCollection();
		$primaryKey = $collection->getPrimaryKey();
		if ($ownerKey !== null && $ownerKey->getCollection() !== $collection) {
			throw new InvalidArgumentException('The supplied owner key belongs to a different collection.');
		}
		if ($fields === $primaryKey) {
			$key = $collection->getKeyFromRecord(array_combine($fields, $tuple));
			if ($ownerKey !== null && ! $ownerKey->equals($key)) {
				throw new InvalidArgumentException('Relation key differs from the supplied owner.');
			}
			$ownerKey = $key;
		}

		$user = $query->execution?->user;
		$fetch = static function (self $query) use ($name, $tuple, $ownerKey, $fields, $primaryKey, $user): array {
			$ref = $query->relation($name);
			$executor = $query->executor ?? throw QueryNotExecutableException::forQuery($query);
			if (
				$query->scopeContext->activeForSource($query) !== []
				|| $query->getConditionList()->count() !== 0
				|| ($ownerKey !== null && $fields !== $primaryKey)
			) {
				if ($ownerKey === null) {
					throw AccessDeniedException::forUser($user);
				}
				$check = $query->copyForCount();
				foreach ($primaryKey as $field) {
					$check->where($check->field($field)->eq(new RecordLiteral($ownerKey->getFieldValue($field))));
				}
				if ($fields !== $primaryKey) {
					foreach ($fields as $index => $field) {
						$check->where($check->field($field)->eq(new RecordLiteral($tuple[$index])));
					}
				}
				$check->select(x()->literal(1)->as('allowed'));
				if ($executor->fetchOne($check) === null) {
					throw AccessDeniedException::forUser($user);
				}
			}

			return LoadRuntime::loadByKey($ref, $tuple, $executor);
		};

		if (! $query->requiresOperation()) {
			return $fetch($query);
		}
		$key = $ownerKey === null ? null : $query->toPhpKey($ownerKey);

		return $query->execute(Action::Get, $key, $fetch);
	}

	public function withoutScope(BackedEnum|string ...$patterns): self
	{
		if ($patterns === []) {
			throw new InvalidArgumentException('SelectQuery::withoutScope() requires at least one scope pattern.');
		}

		$this->scopeContext = $this->scopeContext->without(...$patterns);

		return $this;
	}

	public function getCorrelation(): ?RelationRef
	{
		return $this->correlation;
	}

	public function getScopeConditions(): ConditionList
	{
		return $this->scopeContext->conditionsFor($this);
	}

	public function getQuery(): SelectQuery
	{
		return $this;
	}

	public function getCollection(): CollectionInterface
	{
		if ($this->source instanceof CollectionInterface) {
			return $this->source;
		}

		throw new InvalidArgumentException('Derived query sources do not expose collection metadata.');
	}

	public function getFrom(): CollectionInterface|DerivedSelectQuery
	{
		return $this->source;
	}

	public function getSourceName(): string
	{
		if ($this->source instanceof CollectionInterface) {
			return $this->source->getName();
		}

		return $this->source->getAlias();
	}

	public function getPath(): array
	{
		return [];
	}

	public function isExecutable(): bool
	{
		return $this->executor !== null;
	}

	/** @internal Related queries inherit the executor of this read, including for detached input. */
	public function forExecution(QueryExecutorInterface $executor): self
	{
		if ($this->executor === $executor) {
			return $this;
		}
		$query = $this->copy();
		$query->executor = $executor;

		return $query;
	}

	public function detach(): self
	{
		$this->executor = null;

		return $this;
	}

	public function field(string $name): FieldRef|SourceFieldExpression
	{
		$name = trim($name);

		if ($name === '') {
			throw new InvalidArgumentException('SelectQuery::field() requires a non-empty field name.');
		}

		if ($this->source instanceof DerivedSelectQuery) {
			return $this->source->field($name);
		}

		return $this->referenceField($this->source, $name);
	}

	public function relation(string $name, ?string $as = null): RelationRef
	{
		if (! $this->canLoadRelations()) {
			throw new InvalidArgumentException('Derived query sources do not support relation loading.');
		}

		return $this->referenceNamedRelation($this->source, $name, $as);
	}

	public function __get(string $name): FieldRef|RelationRef|ValueExpressionInterface
	{
		if ($this->source instanceof DerivedSelectQuery) {
			return $this->field($name);
		}

		return $this->referenceMember($this->source, $name);
	}

	public function star(): StarExpression
	{
		if ($this->source instanceof DerivedSelectQuery) {
			return $this->sourceStar ??= new StarExpression($this->source);
		}

		return $this->star ??= new StarExpression($this);
	}

	public function all(): StarExpression
	{
		return $this->star();
	}

	public function as(?string $alias = null): DerivedSelectQuery
	{
		DerivedOutputColumns::assertUniqueNames($this);

		return new DerivedSelectQuery($this, $alias);
	}

	public function copy(): self
	{
		return $this->rebind(SourceMap::empty());
	}

	/**
	 * Allocate local join counterparts, compose them with the inherited anchor
	 * map, then rebind payloads. Nested relation sources resolve structurally
	 * from the anchored query when touched.
	 */
	public function rebind(SourceMap $sources): self
	{
		$sources = $sources->enterQuery($this);
		$ancestor = $sources->remap($this);
		if ($sources->isInspecting() && $ancestor instanceof self && $ancestor !== $this) {
			return $ancestor;
		}
		$source = $this->source;
		if ($source instanceof DerivedSelectQuery && $sources->isInspecting()) {
			$inner = $source->getInnerQuery()->rebind($sources);
			$source = new DerivedSelectQuery($inner, $source->getAlias());
			$sources = $sources->with($this->source, $source);
		}
		$copy = new self($source, $this->executor, $this->gateway, $this->scopeContext, $this->execution, $this->permission, $this->services);
		$sources->query($copy);
		$map = $sources->with($this, $copy);

		foreach ($this->joins as $join) {
			$source = $map->remap($join->getSource());
			$copiedJoin = new Join($copy, $source, $join->getCollection(), $join->getType(), $join->getName());
			$scopedCollections = $join->getPreserveParentScopeCollections();
			if ($scopedCollections !== []) {
				$copiedJoin->preserveParentWhenScoped(...$scopedCollections);
			}
			$copy->joins[] = $copiedJoin;
			$map = $map->with($join, $copiedJoin);
		}

		$copy->selections->rebindFrom($this->selections, $map);
		$copy->conditions->clear();
		$correlation = $this->correlation === null ? null : $map->remap($this->correlation);
		foreach ($this->conditions->getItems() as $item) {
			$condition = $item->getCondition();
			$generated = in_array($condition, $this->correlationConditions, true);
			$rebound = $condition->rebind($generated ? $map->withoutFieldInspection() : $map);
			$copy->conditions->addItem($item->withCondition($rebound));
			if ($generated) {
				$copy->correlationConditions[] = $rebound;
			}
		}
		if ($correlation instanceof RelationRef && count($copy->correlationConditions) === count($this->correlationConditions)) {
			$copy->correlation = $correlation;
		}

		foreach ($this->joins as $join) {
			$join->rebind($map);
		}

		$copy->groups = array_map(
			static fn (ValueExpressionInterface $group): ValueExpressionInterface => $group->rebind($map),
			$this->groups
		);
		$copy->havingConditions = array_map(
			static fn (ConditionInterface $condition): ConditionInterface => $condition->rebind($map),
			$this->havingConditions
		);
		$copy->sorts = array_map(static fn (Sort $sort): Sort => $sort->rebind($map), $this->sorts);

		foreach ($this->relationRefs as $relation) {
			$relation->rebind($map);
		}

		$copy->limit = $this->limit;
		$copy->offset = $this->offset;
		$copy->resultClass = $this->resultClass;
		$copy->writableSession = $this->writableSession;
		$copy->fetchSchema = null;

		return $copy;
	}

	/**
	 * Wrap one or more selection items to attach an alias (`->as()`), tags (`->tag()`), or metadata (`->meta()`).
	 */
	public function selection(string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|SelectionInterface ...$items): Selection
	{
		if ($items === []) {
			throw new InvalidArgumentException('SelectQuery::selection() requires at least one item.');
		}
		if (! array_is_list($items)) {
			throw new InvalidArgumentException('Named selection overrides are not supported; use $query->selection(...)->as(...).');
		}

		return new Selection($this, $items);
	}

	public function select(string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|SelectionInterface|Selection ...$expressions): self
	{
		if ($expressions === []) {
			throw new InvalidArgumentException('SelectQuery::select() requires at least one expression.');
		}

		return $this->applySelectionRequest($expressions, replace: false);
	}

	/**
	 * Replace this query's authored selections while preserving filters, joins, ordering, pagination, and relation constraints.
	 */
	public function reselect(string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|SelectionInterface|Selection ...$expressions): self
	{
		if ($expressions === []) {
			throw new InvalidArgumentException('SelectQuery::reselect() requires at least one expression.');
		}

		return $this->applySelectionRequest($expressions, replace: true);
	}

	/**
	 * @param array<array-key, string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|SelectionInterface|Selection> $expressions
	 */
	private function applySelectionRequest(array $expressions, bool $replace): self
	{
		if (! array_is_list($expressions)) {
			throw new InvalidArgumentException('Named selection overrides are not supported; use $query->selection(...)->as(...).');
		}

		[$batches, $bareRelations, $hasExplicitRequest] = $this->selectionBatches($expressions);
		$previous = $this->selections->getAll();
		$this->selections->applyBatches(
			$batches,
			replace: $replace,
			clearDefault: $hasExplicitRequest,
		);

		try {
			$this->assertNoRelationSelectionCollisions();
		} catch (Throwable $error) {
			$this->selections->clear();
			foreach ($previous as $item) {
				$this->selections->addItem($item);
			}

			throw $error;
		}

		foreach ($bareRelations as $relation) {
			if (! $relation->isSelected()) {
				$relation->load();
			}
		}

		return $this;
	}

	/**
	 * @param list<ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface|AbstractRelationNode> $items
	 * @param list<RelationRef> $bareRelations
	 */
	private function expandSelectionItem(
		string|ValueExpressionInterface|AliasedExpression|StarExpression|SelectQuery|RelationRef|DeferredRef|SelectionInterface $expression,
		?string $alias,
		bool $allowBareRelation,
		array &$items,
		array &$bareRelations,
		bool &$hasExplicitRequest,
	): void {
		if (is_string($expression)) {
			$expression = $this->source instanceof DerivedSelectQuery ? $this->field($expression) : $this->resolvePath($expression);
		}
		if ($expression instanceof DeferredRef) {
			throw RelationSelectionException::invalidRelationFieldReference([], $expression->getSelectionKey());
		}
		if ($expression instanceof RelationRef) {
			if (! $allowBareRelation) {
				throw new InvalidArgumentException('Bare relation references cannot be aliased or tagged with selection(); use a RelationSelection or SelectionInterface.');
			}
			if ($expression->getQuery() !== $this) {
				throw RelationSelectionException::foreignQueryRelation($expression, $this);
			}
			$bareRelations[] = $expression;

			return;
		}

		$hasExplicitRequest = true;

		if ($expression instanceof SelectionInterface) {
			array_push($items, ...SchemaQueryBuilder::compileSelection($this, $expression, $alias));

			return;
		}

		if ($expression instanceof SelectQuery) {
			$expression = new SubqueryExpression($expression);
		}

		if ($alias !== null) {
			if ($expression instanceof AliasedExpression) {
				throw new InvalidArgumentException('Selection is already aliased.');
			}
			if ($expression instanceof StarExpression) {
				throw new InvalidArgumentException('Star selections cannot be aliased.');
			}
			$expression = $expression->as($alias);
		}

		$items[] = $expression;
	}

	public function where(ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('SelectQuery::where() requires at least one condition.');
		}

		[$tags, $meta] = $this->resolveActiveConditionContext();
		$this->conditions->addAll($conditions, $tags, $meta);

		return $this;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function whereTagged(BackedEnum|string|array|TagSet $tags, ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('SelectQuery::whereTagged() requires at least one condition.');
		}

		return $this->withConditionTags($tags, function () use ($conditions): void {
			$this->where(...$conditions);
		});
	}

	public function groupBy(ValueExpressionInterface|SelectQuery ...$expressions): self
	{
		if ($expressions === []) {
			throw new InvalidArgumentException('SelectQuery::groupBy() requires at least one expression.');
		}

		array_push($this->groups, ...array_map($this->normalizeValueExpression(...), $expressions));

		return $this;
	}

	public function having(ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('SelectQuery::having() requires at least one condition.');
		}

		array_push($this->havingConditions, ...$conditions);

		return $this;
	}

	public function orderBy(Sort ...$sorts): self
	{
		if ($sorts === []) {
			throw new InvalidArgumentException('SelectQuery::orderBy() requires at least one sort.');
		}

		array_push($this->sorts, ...$sorts);

		return $this;
	}

	public function limit(?int $limit): self
	{
		if ($limit !== null && $limit < 0) {
			throw new InvalidArgumentException('SelectQuery::limit() requires a non-negative integer or null.');
		}

		$this->limit = $limit;

		return $this;
	}

	public function offset(?int $offset): self
	{
		if ($offset !== null && $offset < 0) {
			throw new InvalidArgumentException('SelectQuery::offset() requires a non-negative integer or null.');
		}

		$this->offset = $offset;

		return $this;
	}

	public function to(string $class): self
	{
		ObjectExportClassValidator::assertSupported($class, $this->getMapperManager());

		$this->resultClass = $class;
		SchemaQueryBuilder::applyTargetClassProjection($this, $class, $this->gateway);

		return $this;
	}

	/** @internal Preserve editable selections when compiling outside a fetch. */
	public function projectionSource(): self
	{
		if ($this->isDerivedSource() || ! ProjectionAliases::needsRouting($this)) {
			return $this;
		}

		$copy = $this->copy();
		ProjectionAliases::resolve($copy);

		return $copy;
	}

	/**
	 * Resolve and return the query's {@see RepresentationSchema} describing its
	 * projected output shape and field provenance without executing any SQL.
	 * Tracking and persistence verify write eligibility separately.
	 */
	public function getRepresentationSchema(): RepresentationSchema
	{
		return (new QueryRepresentationSchemaCompiler())->compile($this);
	}

	public function getResultClass(): ?string
	{
		return $this->resultClass;
	}

	public function writable(WritableQuerySessionInterface $session): self
	{
		if ($this->resultClass === null) {
			throw ObjectExportException::requiresObjectExport();
		}

		ObjectExportClassValidator::assertWritable($this->resultClass, $this->getMapperManager());

		$this->writableSession = $session;

		return $this;
	}

	public function isWritable(): bool
	{
		return $this->writableSession !== null;
	}

	public function getWritableSession(): ?WritableQuerySessionInterface
	{
		return $this->writableSession;
	}

	/**
	 * Place schema from the last {@see fetchAll()} / {@see fetchOne()} begin.
	 *
	 * Compiled when writable or relation loads need schema-driven paths.
	 * Null for plain reads that skip compile (proposal 0003 / lazy schema).
	 */
	public function getFetchSchema(): ?RepresentationSchema
	{
		return $this->fetchSchema;
	}

	public function getSelections(): SelectionList
	{
		return $this->selections;
	}

	public function hasSelectedRelations(): bool
	{
		foreach ($this->relationRefs as $relation) {
			if ($relation->hasSelectedSubtree()) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Selected relation refs in parent-before-child order (including traversal-only
	 * intermediate levels whose descendants are selected).
	 *
	 * @return list<RelationRef>
	 */
	public function getSelectedRelations(): array
	{
		$this->assertNoRelationSelectionCollisions();

		$selected = [];
		foreach ($this->relationRefs as $relation) {
			$this->collectSelectedRelations($relation, $selected);
		}

		return $selected;
	}

	public function get(string $name): ValueExpressionInterface
	{
		$name = trim($name);

		if ($name === '') {
			throw new InvalidArgumentException('SelectQuery::get() requires a non-empty expression name.');
		}

		if (! $this->selections->hasNamedExpression($name)) {
			throw UnknownQueryExpressionException::forQuery($name, $this->getSourceName());
		}

		return $this->selections->getNamedExpression($name);
	}

	public function join(
		CollectionInterface $collection,
		JoinType $type = JoinType::INNER,
		?string $name = null,
		?QuerySourceInterface $source = null,
	): Join {
		$source ??= $this;

		if ($source->getQuery() !== $this) {
			throw new InvalidArgumentException(sprintf(
				'Join source "%s" belongs to a different SelectQuery.',
				$this->describeSource($source),
			));
		}

		$name = trim($name ?? $collection->getName());

		if ($name === '') {
			throw new InvalidArgumentException('Join name cannot be empty.');
		}

		if ($source instanceof RelationRef) {
			$source = $source->getJoinedSource();
		}

		$this->assertJoinNameAvailable($name);

		$join = new Join($this, $source, $collection, $type, $name);
		$this->joins[] = $join;

		return $join;
	}

	/**
	 * @return list<Join>
	 */
	public function getJoins(): array
	{
		return $this->joins;
	}

	/**
	 * @return list<ValueExpressionInterface>
	 */
	public function getGroups(): array
	{
		return $this->groups;
	}

	/**
	 * @return list<ConditionInterface>
	 */
	public function getHavingConditions(): array
	{
		return $this->havingConditions;
	}

	/**
	 * @return list<Sort>
	 */
	public function getSorts(): array
	{
		return $this->sorts;
	}

	public function getLimit(): ?int
	{
		return $this->limit;
	}

	public function getOffset(): ?int
	{
		return $this->offset;
	}

	/**
	 * @return list<array<string, mixed>>|list<object>
	 */
	public function fetchAll(): array
	{
		if ($this->requiresOperation()) {
			return $this->execute(Action::List, null, fn (self $query) => $this->fetchRows($query, single: false));
		}

		return $this->fetchRows($this->fetchQuery(), single: false);
	}

	/**
	 * @internal Read scoped occurrences and their relation bindings without attaching DTOs.
	 * @return list<RecordRepresentation>
	 */
	public function fetchRepresentations(): array
	{
		if ($this->requiresOperation()) {
			return $this->execute(Action::List, null, static fn (self $query) => $query->fetchRepresentations());
		}
		$query = $this->fetchQuery(true);
		$query->fetchSchema = $query->getRepresentationSchema();
		$runtime = $query->createLoadRuntime(managed: true);
		$roots = [];

		try {
			iterator_count($runtime->fetchRows(false, $roots));

			return $roots;
		} finally {
			$runtime->releaseSelections();
		}
	}

	/**
	 * Fetch a page and named counts inside one list operation. Each count ignores
	 * pagination and can omit conditions by tag prefix. Policy and behavior scopes
	 * apply to every statement. The original query retains all its conditions.
	 *
	 * @param array<string, list<BackedEnum|string>> $counts Condition prefixes to omit per count.
	 * @return array{rows: list<array<string, mixed>>|list<object>, counts: array<string, int>}
	 */
	public function fetchWithCounts(array $counts = ['total' => []]): array
	{
		if ($this->requiresOperation()) {
			return $this->execute(Action::List, null, static fn (self $query) => $query->fetchWithCounts($counts));
		}

		$rows = $this->fetchAll();
		$totals = [];
		foreach ($counts as $name => $prefixes) {
			$query = $prefixes === [] ? $this : $this->copy()->withoutConditionPrefix(...$prefixes);
			$totals[$name] = $query->count();
		}

		return ['rows' => $rows, 'counts' => $totals];
	}

	/**
	 * Count matching root rows (or groups) for the current live query without mutating it.
	 *
	 * Copies the query, applies scalar count normalization (no result class, writable
	 * session, order/limit/offset, or relation hydration), keeps joins already on the
	 * query, reshapes to an aggregate select, then runs ordinary {@see fetchOne()}.
	 * Grouped and composite-key shapes wrap via {@see as()} + outer `COUNT(*)`.
	 * Joins needed by predicates/grouping rematerialize during normal translation.
	 */
	public function count(): int
	{
		if ($this->requiresOperation()) {
			return $this->execute(Action::List, null, static fn (self $query) => $query->count());
		}
		$executor = $this->executor ?? throw QueryNotExecutableException::forQuery($this);

		return CountQueryBuilder::count($this, $executor);
	}

	/** @internal */
	public function copyForCount(): self
	{
		$copy = $this->copy();
		$copy->sorts = [];
		$copy->limit = null;
		$copy->offset = null;
		$copy->resultClass = null;
		$copy->writableSession = null;

		foreach ($copy->relationRefs as $relation) {
			$relation->clearSelection();
		}

		$copy->selections->clear();

		return $copy;
	}

	/**
	 * Fetch at most one row. When $identity is provided, constrain by the root
	 * collection primary key (AND with existing wheres) for this execution only.
	 *
	 * @param Key|array<string, mixed>|list<mixed>|string|int|float|bool|null $identity
	 *
	 * @return array<string, mixed>|object|null
	 */
	public function fetchOne(Key|array|string|int|float|bool|null $identity = null): array|object|null
	{
		if ($this->requiresOperation()) {
			$key = $identity === null ? null : $this->getCollection()->getKey($identity);
			if ($identity instanceof Key) {
				$key = $this->toPhpKey($identity);
			}

			return $this->execute($key === null ? Action::List : Action::Get, $key, fn (self $query) => $this->fetchSingle($query, $identity));
		}

		return $this->fetchSingle($this->fetchQuery($identity !== null), $identity);
	}

	private function toPhpKey(Key $key): Key
	{
		$collection = $this->getCollection();
		$values = [];
		foreach ($key->getValues() as $name => $value) {
			$field = $collection->getFields()->get($name);
			$values[$name] = $this->getGateway()->to(
				StorageRepresentation::class,
				$value,
				PhpRepresentation::class,
				LeafNodeResolution::fromField($field),
			);
		}

		return $collection->getKey($values);
	}

	private function fetchSingle(self $executionQuery, Key|array|string|int|float|bool|null $identity): array|object|null
	{
		if ($identity !== null) {
			$executionQuery->applyIdentityConstraint($identity);
		}

		return $this->fetchRows($executionQuery, single: true)[0] ?? null;
	}

	/** @return list<array<string, mixed>>|list<object> */
	private function fetchRows(self $query, bool $single): array
	{
		$session = $query->writableSession;
		$schema = $session === null ? $query->detachedSchema() : $query->getRepresentationSchema();
		if ($session !== null) {
			$schema->assertWritable();
			$session->assertWritable($schema);
		}
		$this->fetchSchema = $query->fetchSchema = $schema;
		$leafFieldMap = $query->projectionFieldMap($schema);
		$runtime = $query->createLoadRuntime($schema, $session !== null);

		$roots = $session === null ? null : [];

		try {
			$rows = $runtime->fetchRows($single, $roots);
			if ($single || $query->resultClass === null) {
				$rows = is_array($rows) ? $rows : iterator_to_array($rows, false);
				if ($query->resultClass === null || $rows === []) {
					return $rows;
				}
			}

			$bind = null;
			if ($session !== null) {
				/** @var WeakMap<object, RecordRepresentation> $bindings */
				$bindings = new WeakMap();
				$bind = self::bindContextualMapping($roots, $bindings, $single);
			}
			/** @var list<object> $objects */
			$objects = $single
				? [$this->mapProjection($rows[0], $leafFieldMap)->to($query->resultClass, $bind)]
				: $this->mapProjection($rows, $leafFieldMap)->collection()->to($query->resultClass, $bind);
			if ($session !== null) {
				unset($rows, $bind, $roots);
				foreach ($objects as $object) {
					if (! isset($bindings[$object])) {
						throw new RuntimeException('Writable result requires a mapped object binding.');
					}
				}
				$session->track($bindings, $runtime->getFetchedRecords(), $runtime->getSlices());
			}

			return $objects;
		} finally {
			if ($session !== null) {
				$runtime->releaseSelections();
			}
		}
	}

	/**
	 * Capture each mapped object's query-time {@see RecordRepresentation} before its
	 * parent constructor can reorder repeated children.
	 *
	 * @param list<RecordRepresentation> $roots
	 * @param WeakMap<object, RecordRepresentation> $bindings
	 */
	private static function bindContextualMapping(array &$roots, WeakMap $bindings, bool $single): Closure
	{
		return static function (MappingNode $node, object $object) use (&$roots, $bindings, $single): void {
			$segments = [];
			while (($parent = $node->getParent()) !== null) {
				$segments[] = $node->getName();
				$node = $parent;
			}
			$segments = array_reverse($segments);
			if ($single) {
				$representation = $roots[0] ?? null;
			} else {
				$index = array_shift($segments);
				$representation = $index !== null ? ($roots[$index] ?? null) : null;
			}
			if ($representation === null) {
				return;
			}

			while ($segments !== []) {
				$key = array_shift($segments);
				$relation = is_string($key) ? $representation->getRelation($key) : null;
				if ($relation === null || $relation->isDeferred()) {
					return;
				}
				if (! $relation->isMany()) {
					$child = $relation->getChild(0);
				} else {
					$index = array_shift($segments);
					$child = is_int($index)
						? $relation->getChild($index)
						: (is_string($index) && ctype_digit($index) ? $relation->getChild((int) $index) : null);
				}
				if ($child === null) {
					return;
				}
				$representation = $child;
			}

			if (isset($bindings[$object]) && $bindings[$object] !== $representation) {
				throw new RuntimeException('A writable object cannot represent multiple fetched occurrences.');
			}
			$bindings[$object] = $representation;
		};
	}

	/**
	 * Whether selected relations or hidden identities require remapping fetched rows.
	 * Every writable session receives implicit identities on flat root reads.
	 */
	public function needsRowAssemble(): bool
	{
		return ProjectionMode::forQuery($this) !== ProjectionMode::Sql;
	}

	/**
	 * @param Key|array<string, mixed>|list<mixed>|string|int|float|bool $identity
	 */
	private function applyIdentityConstraint(Key|array|string|int|float|bool $identity): void
	{
		if (! $this->source instanceof CollectionInterface) {
			throw new InvalidArgumentException(
				'SelectQuery::fetchOne($identity) requires a collection-root query; derived or nested query sources cannot resolve identity.',
			);
		}

		$key = $this->source->getKey($identity);
		$conditions = [];
		foreach ($key->getValues() as $fieldName => $value) {
			$conditions[] = x()->eq($this->field($fieldName), $identity instanceof Key ? new RecordLiteral($value) : $value);
		}

		$this->conditions->replaceByTag(ConditionTag::IDENTITY, ...$conditions);
	}

	/**
	 * @return iterable<array<string, mixed>|object>
	 */
	public function iterate(): iterable
	{
		if ($this->requiresOperation()) {
			return $this->execute(Action::List, null, fn (self $query) => $this->iteratePrepared($query));
		}

		return $this->iteratePrepared($this->fetchQuery());
	}

	/**
	 * @return iterable<array<string, mixed>|object>
	 */
	private function iteratePrepared(self $executionQuery): iterable
	{
		if ($executionQuery->writableSession !== null) {
			throw ObjectExportException::writableIterationUnsupported();
		}
		if ($executionQuery->hasSelectedRelations()) {
			throw RelationSelectionException::iterateNotSupported();
		}
		$schema = $executionQuery->detachedSchema();
		$leafFieldMap = $executionQuery->projectionFieldMap($schema);
		$rows = $executionQuery->createLoadRuntime(schema: $schema)->iterate();

		if ($executionQuery->resultClass === null) {
			return $rows;
		}

		return $executionQuery->mapPublicRows($rows, $executionQuery->resultClass, $leafFieldMap);
	}

	/**
	 * Loaders and SQL translation may add selections and joins. Keep those on
	 * a per-fetch copy; plain root reads preserve the executor's query instance.
	 */
	private function fetchQuery(bool $forceCopy = false): self
	{
		$source = $this->projectionSource();
		if ($source !== $this) {
			return $source;
		}

		if (
			$forceCopy
			|| $this->writableSession !== null
			|| $this->relationRefs !== []
			|| $this->joins !== []
			|| ! $this->scopeContext->isEmpty()
			|| $this->selections->hasValueNodes()
		) {
			return $this->copy();
		}

		return $this;
	}

	private function detachedSchema(): ?RepresentationSchema
	{
		return ! $this->isDerivedSource() && ($this->hasSelectedRelations() || $this->selections->needsSchema())
			? $this->getRepresentationSchema()
			: null;
	}

	private function createLoadRuntime(?RepresentationSchema $schema = null, bool $managed = false): LoadRuntime
	{
		$resolvedSchema = $schema ?? $this->fetchSchema;
		$this->expandStreamableSelections();

		$executor = $this->executor ?? throw QueryNotExecutableException::forQuery($this);

		return new LoadRuntime(
			$this,
			$executor,
			$resolvedSchema,
			$managed,
		);
	}

	/** @internal Expand flat SQL selections only on a prepared execution or translation copy. */
	public function expandStreamableSelections(): void
	{
		// Related stars and streamable ObjectSelections expand onto the execution copy
		// only, after access checks and schema compilation.
		$items = [];
		$changed = false;
		foreach ($this->selections->getAll() as $item) {
			$expression = $item->getExpression();
			if ($expression instanceof StarExpression && $expression->getSource() instanceof RelationRef) {
				$joined = $expression->getSource()->getJoinedSource();
				foreach ($joined->getCollection()->getVisibleFields() as $name) {
					$items[] = $item->withExpression($joined->field($name)->as($name));
				}
				$changed = true;
			} elseif ($expression instanceof ObjectNode && ProjectionMode::isSql($expression)) {
				foreach ($expression->getDescendants() as $leaf) {
					if ($leaf instanceof FieldNode) {
						$items[] = $item->withExpression(
							SchemaQueryBuilder::schemaFieldRef($this, $leaf)->as($leaf->getPath()),
						);
					}
				}
				$changed = true;
			} else {
				$items[] = $item;
			}
		}
		if ($changed) {
			$this->selections->clear();
			foreach ($items as $item) {
				$this->selections->addItem($item);
			}
		}
	}

	/** A derived wrapper continues this statement. A related collection starts a nested read. */
	public function related(CollectionInterface|DerivedSelectQuery $collection): self
	{
		$scope = $collection instanceof DerivedSelectQuery ? $this->scopeContext : $this->scopeContext->forNested();

		return new self($collection, $this->executor, $this->gateway, $scope, $this->execution, services: $this->services);
	}

	/**
	 * @internal Keep correlation keys separate from a dynamic target's public projection.
	 * @param list<string> $fields
	 * @return iterable<array{array<string, mixed>, Closure(): array<string, mixed>}>
	 */
	public function fetchTargetRows(array $fields): iterable
	{
		if ($this->requiresOperation()) {
			return $this->execute(Action::List, null, static fn (self $query) => $query->fetchTargetRows($fields));
		}
		$query = $this->fetchQuery(true);
		$query->fetchSchema = $query->getRepresentationSchema();

		return $query->createLoadRuntime()->targetRows($fields);
	}

	/**
	 * @internal Specialize only this execution's destination before adding correlation keys.
	 * @param list<string> $paths
	 */
	public function forRelationTarget(RelationRef $relation, CollectionInterface $target, array $paths): self
	{
		$query = $this->related($target);
		if ($paths !== []) {
			$query->selectNestedPaths($paths);
		}

		return $relation->targetAccess($query);
	}

	/** @param list<string> $paths */
	private function selectNestedPaths(array $paths): void
	{
		$this->getSelections()->clearDefault();
		foreach ($paths as $path) {
			try {
				$ref = $this->resolvePath($path);
			} catch (UnknownQueryMemberException) {
				$ref = null;
			}
			if (! $ref instanceof FieldRef && ! $ref instanceof DeferredRef) {
				throw new RelationLoaderException("Cannot select '{$path}' on destination '{$this->getCollection()->getName()}'.");
			}
			$source = $ref->getSource();
			for ($parent = $source; $parent instanceof RelationRef && ! $parent->isSelected(); $parent = $parent->getParentRelation()) {
				$parent->getSelections()->clearDefault();
				$parent->load();
			}
			$source->select($ref);
		}
	}

	/**
	 * Build a correlated query over a relation target for EXISTS / NOT EXISTS predicates.
	 *
	 * Does not select, load, or join the relation onto this parent query.
	 *
	 * @param null|callable(SelectQuery): mixed $build
	 */
	public function relatedQuery(
		RelationRef $relation,
		?callable $build = null,
	): SelectQuery {
		if ($relation->getQuery() !== $this) {
			throw RelationQueryException::foreignRelation($relation, $this);
		}

		$loader = $relation->getLoader();
		if (! $loader instanceof SqlLoaderInterface) {
			throw new RelationLoaderException("Loader for '{$relation->getName()}' does not support correlated queries.");
		}
		$target = $loader->correlate($relation);
		$target->correlation = $relation;
		foreach ($target->conditions->getItems() as $item) {
			$target->correlationConditions[] = $item->getCondition();
		}

		if ($build !== null) {
			$build($target);
		}

		return $target;
	}

	public function isDerivedSource(): bool
	{
		return $this->source instanceof DerivedSelectQuery;
	}

	public function canLoadRelations(): bool
	{
		return $this->source instanceof CollectionInterface;
	}

	private function normalizeValueExpression(ValueExpressionInterface|SelectQuery $expression): ValueExpressionInterface
	{
		if ($expression instanceof SelectQuery) {
			return new SubqueryExpression($expression);
		}

		return $expression;
	}

	private function assertJoinNameAvailable(string $name): void
	{
		foreach ($this->joins as $join) {
			if ($join->getName() === $name) {
				throw new InvalidArgumentException(sprintf(
					'Join name "%s" is already used by this query.',
					$name,
				));
			}
		}
	}

	/**
	 * @param iterable<array<string, mixed>> $rows
	 * @param class-string $resultClass
	 * @param ?FieldMap $fieldMap Value leaves for a generic object result.
	 *
	 * @return iterable<object>
	 */
	private function mapPublicRows(iterable $rows, string $resultClass, ?FieldMap $fieldMap): iterable
	{
		foreach ($rows as $row) {
			/** @var object $mapped */
			$mapped = $this->mapProjection($row, $fieldMap)->to($resultClass);

			yield $mapped;
		}
	}

	/** Output paths have already been expanded. Keep keys inside field values literal. */
	private function mapProjection(iterable $rows, ?FieldMap $fieldMap = null): MapBuilder
	{
		$builder = map($rows, gateway: $this->gateway)->args(new ArrayMapperOptions(expandDottedKeys: false));

		return $fieldMap === null ? $builder : $builder->fieldMap($fieldMap);
	}

	/**
	 * Rows already hold converted PHP values. A generic object result must keep each declared
	 * leaf (e.g. a json array) as its value, while groups and relations still become objects.
	 * Inspects selections without compiling a schema so flat reads stay lazy.
	 */
	private function projectionFieldMap(?RepresentationSchema $schema): ?FieldMap
	{
		if ($this->resultClass !== stdClass::class) {
			return null;
		}

		$fields = [];
		if ($schema !== null) {
			self::collectLeafFieldMap($schema, '', $fields);
		} elseif (! $this->isDerivedSource()) {
			$collection = $this->getCollection();
			foreach ($this->selections->getAll() as $item) {
				$expression = $item->getExpression();
				if ($expression instanceof StarExpression) {
					$starSource = $expression->getSource();
					if ($starSource === $this) {
						self::addCollectionLeaves($collection, $fields);
					} elseif ($starSource instanceof RelationRef) {
						self::addCollectionLeaves($starSource->getCollection(), $fields);
					}
				} elseif ($expression instanceof AliasedExpression || $expression instanceof ValueExpressionInterface) {
					$field = $item->getFieldRef()?->getField();
					self::addLeaf($fields, $item->getSelectionKey(), $field?->getType() ?? 'passthrough', $field?->isNullable() ?? true);
				}
			}
		}

		return $fields === [] ? null : FieldMap::fromArray($fields);
	}

	/** @param array<non-empty-string, array{type: non-empty-string, nullable: bool}> $fields */
	private static function collectLeafFieldMap(RepresentationSchema $schema, string $prefix, array &$fields, bool $includeSelf = true): void
	{
		foreach ($schema->getNodes(flatten: true) as $path => $node) {
			$fullPath = $prefix === '' ? $path : $prefix . '.' . $path;
			if ($node instanceof RelationNode) {
				$node->isVisible()
					? self::collectLeafFieldMap($node->getRelatedSchema(), $fullPath, $fields)
					: self::collectLeafFieldMap($node->getRelatedSchema(), $prefix, $fields, false);
			} elseif (! $includeSelf) {
				continue;
			} elseif ($node instanceof FieldNode && $node->isPublic()) {
				$field = $node->getCollection()->getField($node->getFieldName());
				self::addLeaf($fields, $fullPath, $field?->getType() ?? 'passthrough', $field?->isNullable() ?? true);
			} elseif (($node instanceof ComputedNode || $node instanceof ExpressionNode) && $node->isPublic()) {
				self::addLeaf($fields, $fullPath, 'passthrough', true);
			}
		}
	}

	/** @param array<non-empty-string, array{type: non-empty-string, nullable: bool}> $fields */
	private static function addCollectionLeaves(CollectionInterface $collection, array &$fields): void
	{
		foreach ($collection->getVisibleFields() as $name) {
			$field = $collection->getField($name);
			self::addLeaf($fields, $name, $field?->getType() ?? 'passthrough', $field?->isNullable() ?? true);
		}
	}

	/** @param array<non-empty-string, array{type: non-empty-string, nullable: bool}> $fields */
	private static function addLeaf(array &$fields, string $path, string $type, bool $nullable): void
	{
		// Keys FieldMap cannot address fall back to generic mapping.
		foreach (explode('.', $path) as $segment) {
			if ($segment === '' || preg_match('/^\d+$/', $segment) === 1 || strpbrk($segment, '*?[]{}()\\') !== false) {
				return;
			}
		}
		$fields[$path] = ['type' => $type, 'nullable' => $nullable];
	}

	/**
	 * @internal Declared field provenance of a flat SQL result.
	 * @return array<string, FieldInterface>
	 */
	public function getOutputFields(): array
	{
		$fields = [];
		foreach ($this->selections->getAll() as $item) {
			$selection = $item->getExpression();
			if ($selection instanceof StarExpression) {
				$source = $selection->getSource();
				if ($source instanceof self && ! $source->isDerivedSource()) {
					$collection = $source->getCollection();
					foreach ($collection->getVisibleFields() as $name) {
						$fields[$name] = $collection->getFields()->get($name);
					}
				}

				continue;
			}
			$expression = $selection instanceof AliasedExpression ? $selection->getExpression() : $selection;
			if ($expression instanceof FieldRef || $expression instanceof SourceFieldExpression) {
				$field = $expression->getField();
				if ($field !== null) {
					$fields[$selection instanceof SourceFieldExpression ? $selection->getName() : $item->getSelectionKey()] = $field;
				}
			}
		}

		return $fields;
	}

	/** @internal */
	public function getGateway(): ConversionGateway
	{
		return $this->gateway ?? Mapping::getDefaultGateway();
	}

	private function getMapperManager(): MapperManager
	{
		return ($this->gateway ?? Mapping::getDefaultGateway())->getMapperManager();
	}

	private function describeSource(QuerySourceInterface $source): string
	{
		$path = $source->getPath();

		return $path === []
			? $this->getCollection()->getName()
			: implode('.', $path);
	}

	private function assertNoRelationSelectionCollisions(): void
	{
		$rootRelationNames = [];

		foreach ($this->relationRefs as $relation) {
			if ($relation->hasSelectedSubtree()) {
				$rootRelationNames[$relation->getName()] = true;
			}
		}

		if ($rootRelationNames === []) {
			return;
		}

		foreach ($this->selections->getAll() as $selection) {
			$expression = $selection->getExpression();

			if (! $expression instanceof AliasedExpression) {
				continue;
			}

			if (isset($rootRelationNames[$expression->getAlias()])) {
				throw RelationSelectionException::rootAliasCollision($expression->getAlias());
			}
		}

		foreach ($this->relationRefs as $relation) {
			if ($relation->hasSelectedSubtree()) {
				$this->assertNoLevelSelectionCollision($relation);
			}
		}
	}

	/**
	 * Extends the root check above to every selected relation level: an
	 * explicit alias/path at that level cannot collide with one of its own
	 * visible selected child relation names.
	 */
	private function assertNoLevelSelectionCollision(RelationRef $relation): void
	{
		$childNames = [];

		foreach ($relation->getRelationRefs() as $child) {
			if ($child->hasSelectedSubtree() && $child->isVisible()) {
				$childNames[$child->getName()] = true;
			}
		}

		if ($childNames !== []) {
			foreach ($relation->getSelections()->getAll() as $selection) {
				$expression = $selection->getExpression();

				if (! $expression instanceof AliasedExpression) {
					continue;
				}

				if (isset($childNames[$expression->getAlias()])) {
					throw RelationSelectionException::levelAliasCollision($relation->getPath(), $expression->getAlias());
				}
			}
		}

		foreach ($relation->getRelationRefs() as $child) {
			if ($child->hasSelectedSubtree()) {
				$this->assertNoLevelSelectionCollision($child);
			}
		}
	}

	/**
	 * @param list<RelationRef> $selected
	 */
	private function collectSelectedRelations(RelationRef $relation, array &$selected): void
	{
		if (! $relation->hasSelectedSubtree()) {
			return;
		}

		$selected[] = $relation;

		foreach ($relation->getRelationRefs() as $child) {
			$this->collectSelectedRelations($child, $selected);
		}
	}
}
