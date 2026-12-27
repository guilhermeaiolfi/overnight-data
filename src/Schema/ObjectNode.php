<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** A group on the current record. Its children are the same nodes indexed by the schema. */
final readonly class ObjectNode implements RepresentationNode
{
	private string $path;
	public ?ObjectSelection $selection;

	/** @param array<string, FieldNode|ExpressionNode|self|ComputedNode> $children */
	public function __construct(ObjectSelection|string $selection, public array $children)
	{
		$this->selection = $selection instanceof ObjectSelection ? $selection : null;
		$this->path = is_string($selection) ? $selection : $selection->getPath();
	}

	/** @return iterable<FieldNode|ExpressionNode> Fields added by aliases outside the declared selection. */
	public function aliases(): iterable
	{
		foreach ($this->children as $name => $child) {
			if ($child instanceof self) {
				yield from $child->aliases();
			} elseif (! isset($this->selection->children[$name]) && ($child instanceof FieldNode || $child instanceof ExpressionNode)) {
				yield $child;
			}
		}
	}

	/** @return iterable<string, FieldNode|ExpressionNode|self|ComputedNode> */
	public function descendants(): iterable
	{
		foreach ($this->children as $name => $child) {
			yield $this->getPath() . '.' . $name => $child;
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
