<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** Iterate one relation, with a fresh field context for each occurrence. */
final readonly class CollectionNode
{
	/** @param array<string, FieldNode|ObjectNode|CollectionNode|ComputedNode> $children */
	public function __construct(public RelationInterface $relation, public array $children)
	{
		if (! $relation->getCardinality()->isMany()) {
			throw new InvalidSchemaException("Collection '{$relation->getName()}' requires a to-many relation.");
		}
	}
}
