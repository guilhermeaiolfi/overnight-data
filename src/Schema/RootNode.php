<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;

/** The default source and named children of a representation. */
final readonly class RootNode
{
	/** @param array<string, FieldNode|ObjectNode|CollectionNode|ComputedNode> $children */
	public function __construct(public CollectionInterface $collection, public array $children)
	{
	}
}
