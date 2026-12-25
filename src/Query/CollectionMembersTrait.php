<?php

declare(strict_types=1);

namespace ON\Data\Query;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Exception\UnknownQueryFieldException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Exception\UnknownQueryRelationException;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\RelationRef;

/**
 * Shared field/relation member resolution and caching for collection-backed query sources.
 *
 * @internal
 * @phpstan-require-implements QuerySourceInterface
 */
trait CollectionMembersTrait
{
	/**
	 * @var array<string, FieldRef>
	 */
	private array $fieldRefs = [];

	/**
	 * @var array<string, RelationRef>
	 */
	private array $relationRefs = [];

	abstract public function getQuery(): SelectQuery;

	/** @internal Look up an existing relation by its output name. */
	public function findRelationRef(string $output): ?RelationRef
	{
		return $this->relationRefs[$output] ?? null;
	}

	/**
	 * @return list<RelationRef>
	 */
	public function getRelationRefs(): array
	{
		return array_values($this->relationRefs);
	}

	/** @internal Walk a logical path exactly as a chain of property reads. */
	public function resolvePath(string $path): ValueExpressionInterface|RelationRef|DeferredRef
	{
		$parent = $this;
		foreach (explode('.', $path) as $segment) {
			if ($segment === '' || $parent instanceof ValueExpressionInterface) {
				throw UnknownQueryMemberException::forDefinition($path);
			}
			$parent = $parent->__get($segment);
		}

		return $parent;
	}

	protected function resolveCollectionField(CollectionInterface $collection, string $name): FieldRef
	{
		if (isset($this->fieldRefs[$name])) {
			return $this->fieldRefs[$name];
		}

		$field = $collection->getField($name);

		if (! $field instanceof FieldInterface) {
			throw UnknownQueryFieldException::forDefinition($name, $collection->getName());
		}

		return $this->fieldRefs[$name] = new FieldRef($this, $field);
	}

	protected function resolveCollectionRelation(
		CollectionInterface $collection,
		string $name,
		?string $as = null,
	): RelationRef {
		$output = $as ?? $name;
		if (isset($this->relationRefs[$output])) {
			$existing = $this->relationRefs[$output];
			if ($existing->getDefinition()->getName() !== $name) {
				throw $as === null
					? UnknownQueryRelationException::forDefinition($name, $collection->getName())
					: RelationSelectionException::invalidRelationAlias($output);
			}

			return $existing;
		}

		$relation = $collection->getRelation($name);

		if (! $relation instanceof RelationInterface) {
			throw UnknownQueryRelationException::forDefinition($name, $collection->getName());
		}

		return $this->relationRefs[$output] = new RelationRef(
			$this->getQuery(),
			$relation,
			$this instanceof RelationRef ? $this : null,
			$as,
		);
	}

	protected function resolveCollectionMember(CollectionInterface $collection, string $name): FieldRef|RelationRef
	{
		if ($collection->hasField($name)) {
			return $this->resolveCollectionField($collection, $name);
		}

		if ($collection->hasRelation($name)) {
			return $this->resolveCollectionRelation($collection, $name);
		}

		throw UnknownQueryMemberException::forDefinition($name, $collection->getName());
	}
}
