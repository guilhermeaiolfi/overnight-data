<?php

declare(strict_types=1);

namespace ON\Data\Query;

use BackedEnum;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Condition\ConditionList;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Exception\UnknownQueryFieldException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Tag\ConditionTaggableTrait;
use ON\Data\Query\Tag\TagSet;

final class Join implements QuerySourceInterface
{
	use ConditionTaggableTrait;

	private readonly ConditionList $conditions;

	/**
	 * @var array<string, FieldRef>
	 */
	private array $fieldRefs = [];

	public function __construct(
		private readonly SelectQuery $query,
		private readonly QuerySourceInterface $source,
		private readonly CollectionInterface $collection,
		private readonly JoinType $type,
		private readonly string $name,
	) {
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
