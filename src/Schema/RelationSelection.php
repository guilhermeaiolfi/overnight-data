<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** The definition supplies the cardinality and the context for selecting children. */
final readonly class RelationSelection implements ProjectionSelection
{
	/** @param array<array-key, string|FieldInterface|ObjectSelection|self|ComputedNode|array> $children */
	public function __construct(private string|RelationInterface $relation, public array $children)
	{
	}

	public function getPath(): string
	{
		return is_string($this->relation) ? $this->relation : $this->relation->getName();
	}

	public function resolve(CollectionInterface $owner, ?RelationInterface $origin = null): RelationInterface
	{
		$name = $this->getPath();
		$result = ResolvedMember::resolve($origin ?? $owner, $name);
		$relation = $result instanceof ResolvedMember ? $result->member : null;
		if (! $relation instanceof RelationInterface || ($this->relation instanceof RelationInterface && $this->relation !== $relation)) {
			throw new InvalidSchemaException("Unknown relation '{$name}' on '{$owner->getName()}'.");
		}

		return $relation;
	}
}
