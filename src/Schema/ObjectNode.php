<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Schema\Exception\InvalidSchemaException;

/** Group named children without changing their occurrence or source. */
final class ObjectNode implements RepresentationNode
{
	private string $path;
	/** @var array<string, FieldNode|self|ComputedNode> */
	public readonly array $children;

	/** @param string|array<array-key, string|FieldNode|self|ComputedNode> $path */
	public function __construct(string|array $path, string|FieldNode|self|ComputedNode ...$children)
	{
		if (is_array($path)) {
			if ($children !== []) {
				throw new InvalidSchemaException('Pass either a child map or a name and children.');
			}
			$children = $path;
			$path = '';
		}
		$items = [];
		foreach ($children as $key => $child) {
			$child = is_string($child) ? new FieldNode($child) : $child;
			$name = is_string($key) ? $key : $child->getPath();
			if ($name === '' || str_contains($name, '.') || isset($items[$name])) {
				throw new InvalidSchemaException("Invalid or duplicate child '{$name}' on '{$path}'.");
			}
			$items[$name] = $child;
		}
		$this->path = $path;
		$this->children = $items;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function named(string $path): self
	{
		$node = clone $this;
		$node->path = $path;

		return $node;
	}

	/** @return iterable<string, FieldNode|self|ComputedNode> */
	public function descendants(?string $prefix = null): iterable
	{
		foreach ($this->children as $name => $child) {
			$path = ($prefix ?? $this->path) . '.' . $name;
			yield $path => $child;
			if ($child instanceof self) {
				yield from $child->descendants($path);
			}
		}
	}
}
