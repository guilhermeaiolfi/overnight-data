<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Schema\Exception\InvalidSchemaException;

/** A group on the current record. Its children are the same nodes indexed by the schema. */
final readonly class ObjectNode implements ValueNodeInterface
{
	/** @param array<string, ValueNodeInterface> $children */
	public function __construct(private string $path, public array $children)
	{
		if ($path === '') {
			throw new InvalidSchemaException('Representation object schema path cannot be empty.');
		}
	}

	/** @return iterable<string, ValueNodeInterface> */
	public function getDescendants(): iterable
	{
		foreach ($this->children as $name => $child) {
			yield $this->path . '.' . $name => $child;
			if ($child instanceof self) {
				yield from $child->getDescendants();
			}
		}
	}

	/** @internal */
	public function sameBinding(self $other): bool
	{
		if ($this->path !== $other->path || array_keys($this->children) !== array_keys($other->children)) {
			return false;
		}
		foreach ($this->children as $key => $child) {
			$right = $other->children[$key];
			$matches = match (true) {
				$child instanceof FieldNode && $right instanceof FieldNode => $child->sameBinding($right),
				$child instanceof ComputedNode && $right instanceof ComputedNode => $child->sameBinding($right),
				$child instanceof self && $right instanceof self => $child->sameBinding($right),
				default => $child === $right,
			};
			if (! $matches) {
				return false;
			}
		}

		return true;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function isPublic(): bool
	{
		return true;
	}

	/** @return iterable<FieldNode> */
	public function getInputFields(): iterable
	{
		return [];
	}
}
