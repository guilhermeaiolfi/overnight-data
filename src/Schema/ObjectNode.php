<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** A group on the current record. Its children are the same nodes indexed by the schema. */
final readonly class ObjectNode implements RepresentationNode
{
	/** @param array<string, FieldNode|self|ComputedNode> $children */
	public function __construct(private string $path, public array $children)
	{
	}

	/** @return iterable<string, FieldNode|self|ComputedNode> */
	public function descendants(): iterable
	{
		foreach ($this->children as $name => $child) {
			yield $this->path . '.' . $name => $child;
			if ($child instanceof self) {
				yield from $child->descendants();
			}
		}
	}

	public function getPath(): string
	{
		return $this->path;
	}
}
