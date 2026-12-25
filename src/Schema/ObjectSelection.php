<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** Group named children without changing their occurrence or source. */
final class ObjectSelection implements ProjectionSelection
{
	private string $path;
	/** @var array<string, FieldSelection|self|ComputedNode> */
	public readonly array $children;

	/** @param string|array<array-key, string|FieldInterface|FieldSelection|self|ComputedNode> $path */
	public function __construct(string|array $path, string|FieldInterface|FieldSelection|self|ComputedNode ...$children)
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
			$child = is_string($child) || $child instanceof FieldInterface ? new FieldSelection($child) : $child;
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

	public function bind(CollectionInterface $collection, ?RelationPath $relationPath, string $path): ObjectNode
	{
		$children = [];
		foreach ($this->children as $name => $child) {
			$children[$name] = $child instanceof ComputedNode
				? $child
				: $child->bind($collection, $relationPath, $path . '.' . $name);
		}

		return new ObjectNode($path, $children);
	}
}
