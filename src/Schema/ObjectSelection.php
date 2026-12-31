<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** Group named children without changing their occurrence or source. */
final readonly class ObjectSelection implements SelectionInterface
{
	private string $name;

	/** @var array<array-key, string|FieldInterface|SelectionInterface> */
	public array $children;

	/** @param string|array<array-key, string|FieldInterface|SelectionInterface> $path */
	public function __construct(string|array $path, string|FieldInterface|SelectionInterface ...$children)
	{
		if (is_array($path)) {
			if ($children !== []) {
				throw new InvalidSchemaException('Pass either a child map or a name and children.');
			}
			$items = $path;
			$groupName = '';
		} else {
			if ($path === '' || str_contains($path, '.')) {
				throw new InvalidSchemaException("Invalid presentation group name '{$path}'.");
			}
			$items = $children;
			$groupName = $path;
		}

		foreach ($items as $key => $child) {
			if (is_string($key) && ($key === '' || str_contains($key, '.'))) {
				throw new InvalidSchemaException("Invalid child name '{$key}' on '{$groupName}'.");
			}
			if (! is_string($child) && ! $child instanceof FieldInterface && ! $child instanceof SelectionInterface) {
				$label = (string) $key;

				throw new InvalidSchemaException("Invalid child '{$label}' on '{$groupName}'.");
			}
		}

		$this->name = $groupName;
		$this->children = $items;
	}

	public function resolve(SelectionContext $context): array
	{
		return [$context->object($this->name, $this->children)];
	}
}
