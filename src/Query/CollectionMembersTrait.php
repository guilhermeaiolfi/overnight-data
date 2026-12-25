<?php

declare(strict_types=1);

namespace ON\Data\Query;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\DeferredMember;
use ON\Data\Definition\Relation\ExposedField;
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

	protected function referenceField(CollectionInterface|RelationInterface $parent, string $name): FieldRef
	{
		if (isset($this->fieldRefs[$name])) {
			return $this->fieldRefs[$name];
		}
		$member = $parent->resolveMember($name);
		if (! $member instanceof FieldInterface && ! $member instanceof ExposedField) {
			throw UnknownQueryFieldException::forDefinition($name, $parent->getName());
		}

		return $this->fieldRefs[$name] = new FieldRef($this, $member);
	}

	protected function referenceNamedRelation(
		CollectionInterface|RelationInterface $parent,
		string $name,
		?string $as = null,
	): RelationRef {
		$relation = $parent->resolveMember($name);
		if (! $relation instanceof RelationInterface) {
			throw UnknownQueryRelationException::forDefinition($name, $parent->getName());
		}

		return $this->referenceRelation($relation, $as);
	}

	private function referenceRelation(RelationInterface $relation, ?string $as = null): RelationRef
	{
		$name = $relation->getName();
		$output = $as ?? $name;
		if (isset($this->relationRefs[$output])) {
			$existing = $this->relationRefs[$output];
			if ($existing->getDefinition() !== $relation) {
				throw $as === null
					? UnknownQueryRelationException::forDefinition($name, $relation->getParent()->getName())
					: RelationSelectionException::invalidRelationAlias($output);
			}

			return $existing;
		}

		return $this->relationRefs[$output] = new RelationRef(
			$this->getQuery(),
			$relation,
			$this instanceof RelationRef ? $this : null,
			$as,
		);
	}

	protected function referenceMember(CollectionInterface|RelationInterface $parent, string $name): FieldRef|RelationRef|DeferredRef
	{
		if (isset($this->fieldRefs[$name])) {
			return $this->fieldRefs[$name];
		}

		$member = $parent->resolveMember($name);

		return match (true) {
			$member instanceof FieldInterface, $member instanceof ExposedField => $this->fieldRefs[$name] = new FieldRef($this, $member),
			$member instanceof RelationInterface => $this->referenceRelation($member),
			$member instanceof DeferredMember && $this instanceof RelationRef && $name !== '' && ! str_contains($name, '.') =>
				$this->deferred[$name] ??= new DeferredRef($this, $member->name),
			default => throw UnknownQueryMemberException::forDefinition($name, $parent->getName()),
		};
	}
}
