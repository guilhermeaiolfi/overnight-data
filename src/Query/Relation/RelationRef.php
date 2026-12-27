<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Query\CollectionMembersTrait;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\Loader\SqlLoaderInterface;
use ON\Data\Query\Schema\SchemaQueryBuilder;
use ON\Data\Query\Selection\SelectionList;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use ON\Data\Query\SourceMap;
use ON\Data\Query\Tag\ConditionTaggableTrait;
use ON\Data\Query\Tag\SelectionTaggableTrait;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\SelectionContext;
use ON\Data\Schema\SelectionInterface;
use ON\Data\Schema\ValueNodeInterface;
use ON\Database\Query\Tag\TagSet;

final class RelationRef implements QuerySourceInterface
{
	use CollectionMembersTrait;
	use ConditionTaggableTrait;
	use SelectionTaggableTrait;

	/** @var (Closure(SelectQuery): SelectQuery)|null */
	private ?Closure $targetAccess = null;

	/** @var array<string, DeferredRef> */
	private array $deferred = [];

	private ?LoaderInterface $loader = null;

	private ?QuerySourceInterface $joinedSource = null;

	/** @var list<array{RelationInterface, QuerySourceInterface}> */
	private array $joinedSteps = [];

	/** @internal */
	public function bindJoinedStep(RelationInterface $role, QuerySourceInterface $source): void
	{
		$this->joinedSteps[] = [$role, $source];
	}

	/** @internal */
	public function bindJoins(SourceMap $map): SourceMap
	{
		foreach ($this->joinedSteps as [$role, $source]) {
			$map = $map->withIntermediate($this, $role, $map->remap($source));
		}

		return $map->with($this, $map->remap($this->getJoinedSource()));
	}

	private bool $selected = false;

	private bool $visible = true;

	private readonly SelectionList $selections;

	private readonly ConditionList $conditions;

	/**
	 * @var list<Sort>
	 */
	private array $sorts = [];

	private ?int $limit = null;

	private ?int $offset = null;

	private ?LoadStrategy $strategy = null;
	private readonly ?string $alias;

	public function __construct(
		private readonly SelectQuery $query,
		private readonly RelationInterface $relation,
		private readonly ?self $parentRelation = null,
		?string $alias = null,
	) {
		$this->alias = $alias === $relation->getName() ? null : $alias;
		if ($this->alias !== null) {
			$owner = $parentRelation?->getDefinition() ?? $query->getCollection();
			if (! preg_match('/^[a-z_][a-z0-9_-]*$/iD', $this->alias) || $owner->resolveMember($this->alias) !== null) {
				throw RelationSelectionException::invalidRelationAlias($this->alias);
			}
		}
		$this->selections = new SelectionList();
		$this->selections->setDefault($this->all());
		$this->conditions = new ConditionList();
	}

	public function getQuery(): SelectQuery
	{
		return $this->query;
	}

	public function getRelationPath(): RelationPath
	{
		return $this->relation->getRelationPath();
	}

	public function getDefinition(): RelationInterface
	{
		return $this->relation;
	}

	/** @internal Only on the inspected execution copy. */
	public function deferTargetAccess(Closure $access): void
	{
		$this->targetAccess = $access;
	}

	/** @internal */
	public function targetAccess(SelectQuery $target): SelectQuery
	{
		return $this->targetAccess === null ? $target : ($this->targetAccess)($target);
	}

	public function getFixedDefinition(): FixedTargetRelationInterface
	{
		return RelationTarget::requireFixed($this->relation);
	}

	public function getParentRelation(): ?self
	{
		return $this->parentRelation;
	}

	public function isSelected(): bool
	{
		return $this->selected;
	}

	public function hasSelectedSubtree(): bool
	{
		if ($this->selected) {
			return true;
		}

		foreach ($this->relationRefs as $child) {
			if ($child->hasSelectedSubtree()) {
				return true;
			}
		}

		return false;
	}

	public function isVisible(): bool
	{
		return $this->visible;
	}

	public function getSelections(): SelectionList
	{
		return $this->selections;
	}

	public function hasDefaultSelection(): bool
	{
		return $this->selections->hasDefault();
	}

	/**
	 * @param list<ConditionInterface> $conditions
	 */
	public function setConditions(array $conditions): self
	{
		$this->conditions->clear();
		$this->conditions->addAll(array_values($conditions), ConditionTag::USER);

		return $this;
	}

	/**
	 * @return list<Sort>
	 */
	public function getSorts(): array
	{
		return $this->sorts;
	}

	/**
	 * @param list<Sort> $sorts
	 */
	public function setSorts(array $sorts): self
	{
		$this->sorts = array_values($sorts);

		return $this;
	}

	public function getStrategy(): ?LoadStrategy
	{
		return $this->strategy;
	}

	public function getLimit(): ?int
	{
		return $this->limit;
	}

	public function getOffset(): int
	{
		return $this->offset ?? 0;
	}

	public function hasOffset(): bool
	{
		return $this->offset !== null;
	}

	public function hasPagination(): bool
	{
		return $this->getLimit() !== null || $this->hasOffset();
	}

	public function hasMembershipConstraints(): bool
	{
		return $this->getConditions() !== [] || $this->hasPagination();
	}

	/** Completeness relative to this relation's definition for the current execution. */
	public function getLoadKnowledge(): RelationLoadKnowledge
	{
		return $this->hasMembershipConstraints() || $this->query->getScopeContext()->restrictsRelation($this->relation)
			? RelationLoadKnowledge::Partial
			: RelationLoadKnowledge::Full;
	}

	public function getParentSource(): QuerySourceInterface
	{
		return $this->parentRelation?->getJoinedSource()
			?? $this->query;
	}

	public function getJoinedSource(): QuerySourceInterface
	{
		if ($this->joinedSource !== null) {
			return $this->joinedSource;
		}
		$loader = $this->getLoader();
		if (! $loader instanceof SqlLoaderInterface) {
			throw new RelationLoaderException("Loader for '{$this->getName()}' does not support joins.");
		}

		return $this->joinedSource = $loader->join($this);
	}

	public function hasJoinedSource(): bool
	{
		return $this->joinedSource !== null;
	}

	/**
	 * Install an already materialized relation join on this branch.
	 *
	 * Separate from {@see getJoinedSource()}: copying must attach the mapped
	 * join without asking a loader to create another one.
	 */
	public function setJoinedSource(QuerySourceInterface $source): void
	{
		if ($this->joinedSource !== null && $this->joinedSource !== $source) {
			throw new LogicException('A relation reference cannot set two joined sources.');
		}

		$this->joinedSource = $source;
	}

	public function rebind(SourceMap $sources): self
	{
		$target = $sources->remap($this);

		if (! $target instanceof self) {
			throw new LogicException(sprintf(
				'RelationRef::rebind() requires a RelationRef counterpart, got %s.',
				$target::class,
			));
		}

		if ($this->hasJoinedSource()) {
			$joinedSource = $sources->remap($this->getJoinedSource());
			$target->setJoinedSource($joinedSource);
			foreach ($this->joinedSteps as [$role, $step]) {
				$target->bindJoinedStep($role, $sources->remap($step));
			}
		}

		$target->targetAccess = $this->targetAccess;
		$target->visible = $this->visible;

		$target->selections->rebindFrom($this->selections, $sources);
		$target->selected = $this->selected;

		$target->conditions->clear();
		foreach ($this->conditions->rebind($sources)->getItems() as $item) {
			$target->conditions->addItem($item);
		}
		$target->sorts = array_map(
			static fn (Sort $sort): Sort => $sort->rebind($sources),
			$this->sorts
		);
		$target->strategy = $this->strategy;
		$target->limit = $this->limit;
		$target->offset = $this->offset;

		foreach ($this->relationRefs as $relation) {
			$relation->rebind($sources);
		}

		return $target;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->getRelationPath()->destination ?? throw new LogicException("Relation '{$this->getName()}' requires a source row to resolve its target.");
	}

	public function getName(): string
	{
		return $this->alias ?? $this->getDefinition()->getName();
	}

	public function getAlias(): ?string
	{
		return $this->alias;
	}

	public function hasAliasedPath(): bool
	{
		return $this->alias !== null || ($this->parentRelation?->hasAliasedPath() ?? false);
	}

	/**
	 * @return list<string>
	 */
	public function getPath(): array
	{
		$path = $this->parentRelation?->getPath() ?? [];
		$path[] = $this->getName();

		return $path;
	}

	public function getPathKey(): string
	{
		return implode('.', $this->getPath());
	}

	/**
	 * True when this relation is a strict nested path under $ancestor on the same query.
	 * A root {@see SelectQuery} (empty path) matches any relation on that query.
	 */
	public function isUnder(QuerySourceInterface $ancestor): bool
	{
		if ($this->getQuery() !== $ancestor->getQuery()) {
			return false;
		}

		$ancestorPath = $ancestor->getPath();
		$path = $this->getPath();

		if (count($path) <= count($ancestorPath)) {
			return false;
		}

		return array_slice($path, 0, count($ancestorPath)) === $ancestorPath;
	}

	/**
	 * Path segments of this relation relative to $ancestor (requires {@see isUnder()}).
	 *
	 * @return list<string>
	 */
	public function relativeTo(QuerySourceInterface $ancestor): array
	{
		return array_values(array_slice($this->getPath(), count($ancestor->getPath())));
	}

	public function field(string $name): FieldRef
	{
		return $this->referenceField($this->relation, $name);
	}

	public function relation(string $name, ?string $as = null): self
	{
		return $this->referenceNamedRelation($this->relation, $name, $as);
	}

	public function all(): StarExpression
	{
		return $this->star();
	}

	public function star(): StarExpression
	{
		return new StarExpression($this);
	}

	/**
	 * Select this level's own visible/star projection, aliases, or child
	 * relations — mirrors {@see SelectQuery::select()} for a nested level.
	 *
	 * String field names are identity-aliased own fields at this level —
	 * the short form for everyday projections:
	 * `select('id', 'title')` ≡ `select($this->id, $this->title)`.
	 *
	 * Selecting a child relation only marks it loaded/visible; it does not
	 * clear this level's default field selection (traversal-only intent),
	 * matching {@see SelectQuery::select()}'s handling of bare RelationRefs.
	 * Any scalar/value argument replaces this level's scalar projection.
	 */
	public function select(string|ValueExpressionInterface|AliasedExpression|StarExpression|self|DeferredRef|SelectionInterface ...$expressions): self
	{
		$this->assertSelectable();

		if ($expressions === []) {
			throw RelationSelectionException::emptyRelationSelection($this->getPath());
		}

		$normalized = $this->normalizeSelectExpressions($expressions);

		if ($normalized !== []) {
			[$tags, $meta] = $this->resolveActiveSelectionContext();
			$this->selections->clear();
			$this->selections->addAll($normalized, $tags, $meta);
		}

		$this->markSelected();

		return $this;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function selectTagged(
		BackedEnum|string|array|TagSet $tags,
		string|ValueExpressionInterface|AliasedExpression|StarExpression|self|DeferredRef|SelectionInterface ...$expressions,
	): self {
		$this->assertSelectable();

		if ($expressions === []) {
			throw RelationSelectionException::emptyRelationSelection($this->getPath());
		}

		$normalized = $this->normalizeSelectExpressions($expressions);

		if ($normalized !== []) {
			$this->withSelectionTags($tags, function () use ($normalized): void {
				[$resolvedTags, $meta] = $this->resolveActiveSelectionContext();
				$this->selections->clearDefault();
				$this->selections->addAll($normalized, $resolvedTags, $meta);
			});
		}

		$this->markSelected();

		return $this;
	}

	/**
	 * @param list<string|ValueExpressionInterface|AliasedExpression|StarExpression|self|DeferredRef|SelectionInterface> $expressions
	 * @return list<ValueExpressionInterface|AliasedExpression|StarExpression|DeferredRef|ValueNodeInterface>
	 */
	private function normalizeSelectExpressions(array $expressions): array
	{
		$normalized = [];
		$seenOwnFields = [];

		foreach ($expressions as $expression) {
			if (is_string($expression)) {
				if (trim($expression) === '' || in_array('', explode('.', $expression), true)) {
					throw RelationSelectionException::invalidRelationFieldName($this->getPath(), $expression);
				}
				$name = $expression;

				try {
					$expression = $this->resolvePath($name);
				} catch (UnknownQueryMemberException) {
					throw RelationSelectionException::unknownRelationField($this->getPath(), $name);
				}
				if ($expression instanceof FieldRef && $expression->getSource() !== $this) {
					$expression = AliasedExpression::label($expression, $name);
				}
			}
			if ($expression instanceof SelectionInterface) {
				if ($this->getRelationPath()->destination === null) {
					throw new RelationLoaderException("Dynamic relation '{$this->getName()}' requires field paths or its default selection.");
				}
				foreach ((new SelectionContext($this->getCollection(), $this->relation))->compileSelection($expression) as $node) {
					if ($node instanceof FieldNode) {
						$normalized[] = SchemaQueryBuilder::fieldNodeToSelection($this, $node);
					} elseif ($node instanceof ValueNodeInterface) {
						$normalized[] = $node;
					} else {
						throw new InvalidArgumentException("Relation selection '{$node->getPath()}' is not supported here.");
					}
				}

				continue;
			}
			if ($expression instanceof self) {
				if ($expression->getQuery() !== $this->query) {
					throw RelationSelectionException::foreignQueryRelation($expression, $this->query);
				}

				if (! $expression->isSelected()) {
					$expression->load();
				}

				continue;
			}

			if ($expression instanceof DeferredRef && $expression->getSource() !== $this) {
				throw RelationSelectionException::invalidRelationFieldReference($this->getPath(), $expression->getSelectionKey());
			}
			if ($expression instanceof DeferredRef) {
				$normalized[] = $expression;

				continue;
			}

			$fieldRef = match (true) {
				$expression instanceof FieldRef => $expression,
				$expression instanceof AliasedExpression && $expression->getExpression() instanceof FieldRef => $expression->getExpression(),
				default => null,
			};
			if ($fieldRef !== null) {
				$source = $fieldRef->getSource();
				if ($source !== $this && ! ($source instanceof self && $source->isUnder($this))) {
					throw RelationSelectionException::invalidRelationFieldReference(
						$this->getPath(),
						implode('.', $fieldRef->getPath()),
					);
				}
			}

			$item = $this->normalizeSelectExpression($expression);

			if (
				$item instanceof AliasedExpression
				&& $item->getExpression() instanceof FieldRef
				&& $item->getExpression()->getSource() === $this
				&& $item->getExpression()->getField()->getName() === $item->getAlias()
			) {
				$fieldName = $item->getExpression()->getField()->getName();

				if (isset($seenOwnFields[$fieldName])) {
					continue;
				}

				$seenOwnFields[$fieldName] = true;
			}

			$normalized[] = $item;
		}

		return $normalized;
	}

	public function load(): self
	{
		$this->markSelected();

		return $this;
	}

	public function visible(bool $visible = true): self
	{
		if ($this->selected && ! $visible) {
			throw RelationSelectionException::hiddenLoadedRelation($this->getPath());
		}

		$this->visible = $visible;

		return $this;
	}

	public function hidden(): self
	{
		return $this->visible(false);
	}

	public function where(ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('RelationRef::where() requires at least one condition.');
		}

		$this->assertSelectable();

		[$tags, $meta] = $this->resolveActiveConditionContext();
		$this->conditions->addAll($conditions, $tags, $meta);
		$this->selected = true;

		return $this;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function whereTagged(BackedEnum|string|array|TagSet $tags, ConditionInterface ...$conditions): self
	{
		$this->assertSelectable();

		if ($conditions === []) {
			throw new InvalidArgumentException('RelationRef::whereTagged() requires at least one condition.');
		}

		return $this->withConditionTags($tags, function () use ($conditions): void {
			$this->where(...$conditions);
		});
	}

	public function orderBy(Sort ...$sorts): self
	{
		if ($sorts === []) {
			throw new InvalidArgumentException('RelationRef::orderBy() requires at least one sort.');
		}

		$this->assertSelectable();

		array_push($this->sorts, ...$sorts);
		$this->selected = true;

		return $this;
	}

	public function strategy(?LoadStrategy $strategy): self
	{
		if ($strategy !== null) {
			$this->assertSelectable();
			$this->selected = true;
		}

		$this->strategy = $strategy;

		return $this;
	}

	public function join(): self
	{
		return $this->strategy(LoadStrategy::JOIN);
	}

	public function separate(): self
	{
		return $this->strategy(LoadStrategy::SEPARATE_QUERY);
	}

	public function limit(int $limit): self
	{
		$this->assertSelectable();

		if ($limit < 1) {
			throw RelationSelectionException::invalidRelationLimit($this->getPath(), $limit);
		}

		$this->limit = $limit;
		$this->markSelected();

		return $this;
	}

	public function offset(int $offset): self
	{
		$this->assertSelectable();

		if ($offset < 0) {
			throw RelationSelectionException::invalidRelationOffset($this->getPath(), $offset);
		}

		$this->offset = $offset;
		$this->markSelected();

		return $this;
	}

	public function __get(string $name): FieldRef|DeferredRef|self
	{
		return $this->referenceMember($this->relation, $name);
	}

	/**
	 * Clear selection/load intent without dropping join or filter configuration.
	 *
	 * Used by {@see SelectQuery::count()} so relation references remain usable in
	 * WHERE/joins while {@see SelectQuery::hasSelectedRelations()} stays false.
	 *
	 * @internal
	 */
	public function clearSelection(): void
	{
		$this->selected = false;
		$this->strategy = null;
		$this->limit = null;
		$this->offset = null;
		$this->selections->setDefault($this->all());

		foreach ($this->relationRefs as $relation) {
			$relation->clearSelection();
		}
	}

	private function markSelected(): void
	{
		$this->assertSelectable();
		$this->selected = true;
	}

	private function assertSelectable(): void
	{
		if (! $this->visible) {
			throw RelationSelectionException::hiddenLoadedRelation($this->getPath());
		}
	}

	/**
	 * Bare own-level FieldRefs get an identity alias so their selection key
	 * is the plain field name (matching root, whose empty path already makes
	 * bare FieldRef selection keys plain); every other expression (aliases,
	 * star, flat related FieldRefs) is used as-is.
	 */
	private function normalizeSelectExpression(
		ValueExpressionInterface|AliasedExpression|StarExpression $expression,
	): ValueExpressionInterface|AliasedExpression|StarExpression {
		if ($expression instanceof FieldRef && $expression->getSource() === $this) {
			return $expression->as($expression->getName());
		}

		return $expression;
	}

	public function getLoader(): LoaderInterface
	{
		return $this->loader ??= $this->query->resolveLoader($this);
	}
}
