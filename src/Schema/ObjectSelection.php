<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** Group named children without changing their occurrence or source. */
final class ObjectSelection implements ProjectionSelection
{
	private string $path;
	/** @var array<string, string|FieldInterface|self|ComputedNode> */
	public readonly array $children;

	/** @param string|array<array-key, string|FieldInterface|self|ComputedNode> $path */
	public function __construct(string|array $path, string|FieldInterface|self|ComputedNode ...$children)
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
			$name = is_string($key) ? $key : match (true) {
				is_string($child) => $child,
				$child instanceof FieldInterface => $child->getName(),
				default => $child->getPath(),
			};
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

	public function bind(CollectionInterface $collection, ?RelationInterface $relation, string $path): ObjectNode
	{
		$children = [];
		foreach ($this->children as $name => $child) {
			$childPath = $path . '.' . $name;
			$children[$name] = match (true) {
				$child instanceof ComputedNode => $child,
				$child instanceof self => $child->bind($collection, $relation, $childPath),
				default => SchemaFields::bindField($collection, $relation, $child, $childPath),
			};
		}

		return new ObjectNode($path, $children);
	}

	/** @internal True when this group contains an empty object or a PHP ComputedNode. */
	public function requiresAssembly(): bool
	{
		if ($this->children === []) {
			return true;
		}
		foreach ($this->children as $child) {
			if ($child instanceof ComputedNode || ($child instanceof self && $child->requiresAssembly())) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @internal
	 * @return list<string>
	 */
	public function leafPaths(?string $prefix = null): array
	{
		$prefix ??= $this->path;
		if ($this->children === []) {
			return [$prefix];
		}

		$paths = [];
		foreach ($this->children as $name => $child) {
			$path = $prefix . '.' . $name;
			if ($child instanceof self) {
				array_push($paths, ...$child->leafPaths($path));
			} else {
				$paths[] = $path;
			}
		}

		return $paths;
	}
}
