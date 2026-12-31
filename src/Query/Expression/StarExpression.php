<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\ExpressionFactory;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use function ON\Data\Query\x;
use ON\Data\Schema\FieldNode;
use WeakMap;

final class StarExpression implements SelectionExpressionInterface
{
	/** @var WeakMap<CollectionInterface|RelationInterface, list<FieldNode>>|null */
	private ?WeakMap $bindings = null;

	public function __construct(
		private readonly QuerySourceInterface $source,
	) {
	}

	public function getSource(): QuerySourceInterface
	{
		return $this->source;
	}

	public function getQuery(): SelectQuery
	{
		return $this->source->getQuery();
	}

	public function getSelectionKey(): string
	{
		return implode('.', [...$this->source->getPath(), '*']);
	}

	public function rebind(SourceMap $sources): self
	{
		$source = $sources->remap($this->source);

		if ($source === $this->source) {
			return $this;
		}

		$star = $source->all();
		// Copies share definition bindings, never a query source or a user's permissions.
		$star->bindings = $this->bindings ??= new WeakMap();

		return $star;
	}

	/**
	 * Only a local star contributes fields to this representation level.
	 * Joined stars belong to the SQL statement.
	 *
	 * @internal
	 * @return list<FieldNode>
	 */
	public function resolve(SelectQuery|RelationRef $level): array
	{
		if ($this->source !== $level) {
			return [];
		}

		$collection = $level->getCollection();
		$origin = $level instanceof RelationRef ? $level->getDefinition() : null;
		$this->bindings ??= new WeakMap();

		return $this->bindings[$origin ?? $collection] ??= FieldNode::defaults($collection, $origin);
	}

	public function count(): AggregateExpression
	{
		return $this->factory()->count($this);
	}

	private function factory(): ExpressionFactory
	{
		return x();
	}
}
