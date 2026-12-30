<?php

declare(strict_types=1);

namespace ON\Data\Query;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\UnknownQueryFieldException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Tag\ConditionTaggableTrait;
use ON\Database\Query\Tag\TagSet;

final class Join implements QuerySourceInterface
{
	use ConditionTaggableTrait;

	private readonly ConditionList $conditions;

	/**
	 * @var array<string, FieldRef>
	 */
	private array $fieldRefs = [];

	/**
	 * Collections whose active scopes widen this join to LEFT to preserve parent rows.
	 *
	 * @var list<CollectionInterface>
	 */
	private array $preserveParentScopeCollections = [];

	public function __construct(
		private readonly SelectQuery $query,
		private readonly QuerySourceInterface $source,
		private readonly CollectionInterface $collection,
		private readonly JoinType $type,
		private readonly string $name,
	) {
		$collection->assertBuilt('Join');
		$this->conditions = new ConditionList();
	}

	public function on(ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('Join::on() requires at least one condition.');
		}

		[$tags, $meta] = $this->resolveActiveConditionContext();
		$this->conditions->addAll($conditions, $tags, $meta);

		return $this;
	}

	/**
	 * @param BackedEnum|string|list<BackedEnum|string>|TagSet $tags
	 */
	public function onTagged(BackedEnum|string|array|TagSet $tags, ConditionInterface ...$conditions): self
	{
		if ($conditions === []) {
			throw new InvalidArgumentException('Join::onTagged() requires at least one condition.');
		}

		return $this->withConditionTags($tags, function () use ($conditions): void {
			$this->on(...$conditions);
		});
	}

	public function onKeys(RelationKeyPairing $pairing): self
	{
		foreach ($pairing->getPairs() as $pair) {
			$this->on(x()->eq($this->source->field($pair['left']), $this->field($pair['right'])));
		}

		return $this;
	}

	public function getQuery(): SelectQuery
	{
		return $this->query;
	}

	public function getSource(): QuerySourceInterface
	{
		return $this->source;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getType(): JoinType
	{
		return $this->type;
	}

	public function getScopeConditions(): ConditionList
	{
		return $this->query->getScopeContext()->conditionsFor($this);
	}

	public function preserveParentWhenScoped(CollectionInterface ...$collections): self
	{
		if ($collections === []) {
			$collections = [$this->collection];
		}

		foreach ($collections as $collection) {
			$collection->assertBuilt('Join::preserveParentWhenScoped()');
		}

		$existing = [];
		foreach ($this->preserveParentScopeCollections as $collection) {
			$existing[spl_object_id($collection)] = true;
		}

		foreach ($collections as $collection) {
			$id = spl_object_id($collection);
			if (! isset($existing[$id])) {
				$existing[$id] = true;
				$this->preserveParentScopeCollections[] = $collection;
			}
		}

		return $this;
	}

	/**
	 * @internal
	 *
	 * @return list<CollectionInterface>
	 */
	public function getPreserveParentScopeCollections(): array
	{
		return $this->preserveParentScopeCollections;
	}

	public function effectiveType(ScopeContext $context): JoinType
	{
		if ($this->preserveParentScopeCollections === []) {
			return $this->type;
		}

		if ($this->type === JoinType::LEFT) {
			return JoinType::LEFT;
		}

		if ($this->source instanceof self && $this->source->effectiveType($context) === JoinType::LEFT) {
			return JoinType::LEFT;
		}

		foreach ($this->preserveParentScopeCollections as $collection) {
			if ($context->hasActiveFor($collection)) {
				return JoinType::LEFT;
			}
		}

		return $this->type;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getPath(): array
	{
		return [$this->name];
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

	public function rebind(SourceMap $sources): self
	{
		/** @var self $target */
		$target = $sources->remap($this);

		$target->conditions->clear();
		foreach ($this->conditions->rebind($sources)->getItems() as $item) {
			$target->conditions->addItem($item);
		}

		return $target;
	}

	public function field(string $name): FieldRef
	{
		if (isset($this->fieldRefs[$name])) {
			return $this->fieldRefs[$name];
		}

		$field = $this->collection->getField($name);

		if (! $field instanceof FieldInterface) {
			throw UnknownQueryFieldException::forDefinition($name, $this->collection->getName());
		}

		return $this->fieldRefs[$name] = new FieldRef($this, $field);
	}

	public function __get(string $name): FieldRef
	{
		if ($this->collection->hasField($name)) {
			return $this->field($name);
		}

		throw UnknownQueryMemberException::forDefinition($name, $this->collection->getName());
	}

	public function all(): StarExpression
	{
		return $this->star();
	}

	public function star(): StarExpression
	{
		return new StarExpression($this);
	}
}
