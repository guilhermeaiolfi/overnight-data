<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Schema\Exception\InvalidSchemaException;

/** A group on the current record. Its children are the same nodes indexed by the schema. */
final readonly class ObjectNode implements ValueNodeInterface
{
	private bool $requiresAssembly;

	/** @param array<string, ValueNodeInterface> $children */
	public function __construct(private string $path, public array $children)
	{
		if ($path === '') {
			throw new InvalidSchemaException('Representation object schema path cannot be empty.');
		}

		$requiresAssembly = $children === [];
		foreach ($children as $child) {
			if ($child->requiresAssembly()) {
				$requiresAssembly = true;

				break;
			}
		}
		$this->requiresAssembly = $requiresAssembly;
	}

	/** @return iterable<string, ValueNodeInterface> */
	public function descendants(): iterable
	{
		foreach ($this->children as $name => $child) {
			yield $this->path . '.' . $name => $child;
			if ($child instanceof self) {
				yield from $child->descendants();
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

	public function requiresAssembly(): bool
	{
		return $this->requiresAssembly;
	}

	/** @return iterable<FieldNode> */
	public function inputFields(): iterable
	{
		return [];
	}
}
