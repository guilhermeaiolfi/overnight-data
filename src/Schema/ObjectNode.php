<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Schema\Exception\InvalidSchemaException;

/** Group fields or computations from the current record without traversing a relation. */
final readonly class ObjectNode implements ComputedNode
{
	/** @var array<string, string|ComputedNode> */
	private array $children;

	public function __construct(private string $path, string|ComputedNode ...$children)
	{
		$items = [];
		foreach ($children as $child) {
			$name = is_string($child) ? $child : $child->getPath();
			if ($name === '' || isset($items[$name])) {
				throw new InvalidSchemaException("Invalid or duplicate child '{$name}' on '{$path}'.");
			}
			$items[$name] = $child;
		}
		$this->children = $items;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function inputs(): array
	{
		$fields = [];
		foreach ($this->children as $child) {
			foreach (is_string($child) ? [$child] : $child->inputs() as $field) {
				$fields[$field] = true;
			}
		}

		return array_keys($fields);
	}

	public function evaluate(array $values): array
	{
		$result = [];
		foreach ($this->children as $path => $child) {
			$result[$path] = is_string($child)
				? $values[$child]
				: $child->evaluate(array_intersect_key($values, array_flip($child->inputs())));
		}

		return $result;
	}
}
