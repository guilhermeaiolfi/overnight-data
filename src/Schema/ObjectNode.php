<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use function array_key_exists;
use function array_keys;
use function array_slice;
use function count;
use function explode;
use function implode;
use InvalidArgumentException;
use function is_array;
use function is_string;
use ON\Data\Schema\Exception\InvalidSchemaException;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;

/** A group on the current record. Its children are the same nodes indexed by the schema. */
final readonly class ObjectNode implements ValueNodeInterface
{
	/** @var array<string, ValueNodeInterface> */
	public array $children;

	/** @param array<string, ValueNodeInterface> $children */
	public function __construct(private string $path, array $children)
	{
		if ($path === '') {
			throw new InvalidSchemaException('Representation object schema path cannot be empty.');
		}
		if (str_starts_with($path, '.') || str_ends_with($path, '.') || str_contains($path, '..')) {
			throw new InvalidSchemaException("Invalid presentation segment '{$path}'.");
		}

		// Copy by value so caller array references cannot mutate this immutable node.
		$copied = [];
		foreach ($children as $name => $child) {
			if (! is_string($name) || $name === '' || str_contains($name, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '" . (string) $name . "'.");
			}
			$childPath = $path . '.' . $name;
			if (! $child instanceof ValueNodeInterface) {
				throw new InvalidSchemaException("Node '{$childPath}' cannot be nested inside a presentation group.");
			}
			if ($child->getPath() !== $childPath) {
				throw new InvalidSchemaException("Node path '{$child->getPath()}' does not match insertion path '{$childPath}'.");
			}
			$copied[$name] = $child;
		}
		$this->children = $copied;
	}

	public static function wrap(ValueNodeInterface $node): self
	{
		$segments = explode('.', $node->getPath());
		$count = count($segments);
		if ($count < 2) {
			throw new InvalidSchemaException('Wrapping a node in an ObjectNode requires at least two path segments.');
		}

		$wrapped = $node;
		for ($i = $count - 1; $i >= 1; --$i) {
			$wrapped = new self(implode('.', array_slice($segments, 0, $i)), [$segments[$i] => $wrapped]);
		}
		assert($wrapped instanceof self);

		return $wrapped;
	}

	public function merge(self $incoming): self
	{
		if ($incoming->path !== $this->path) {
			throw new InvalidSchemaException("Cannot merge ObjectNode '{$incoming->path}' into '{$this->path}'.");
		}
		if ($incoming->children === []) {
			return $this;
		}

		$children = $this->children;
		foreach ($incoming->children as $name => $child) {
			$childPath = $this->path . '.' . $name;
			if (! array_key_exists($name, $children)) {
				$children[$name] = $child;

				continue;
			}
			$current = $children[$name];
			if ($child instanceof self && $current instanceof self) {
				$children[$name] = $current->merge($child);

				continue;
			}

			throw new InvalidSchemaException(
				$child instanceof self || $current instanceof self
					? "Conflicting dotted-key path '{$childPath}'."
					: sprintf("Representation schema already contains path '%s'.", $childPath),
			);
		}

		return new self($this->path, $children);
	}

	/** Validate a partial array against direct children, leaving leaf values to their field or computation. */
	public function assertShape(mixed $value): void
	{
		if (! is_array($value)) {
			throw new InvalidArgumentException("Presentation group '{$this->path}' requires an array keyed by name.");
		}
		foreach ($value as $name => $item) {
			$child = $this->children[$name] ?? throw new InvalidArgumentException("Unknown presentation path '{$this->path}.{$name}'.");
			if ($child instanceof self) {
				$child->assertShape($item);
			}
		}
	}

	public function find(string $path): ?ValueNodeInterface
	{
		if ($path === $this->path) {
			return $this;
		}
		$prefix = $this->path . '.';
		if (! str_starts_with($path, $prefix)) {
			return null;
		}

		$segments = explode('.', substr($path, strlen($prefix)));
		$current = $this;
		$last = count($segments) - 1;
		foreach ($segments as $i => $segment) {
			$child = $current->children[$segment] ?? null;
			if ($child === null) {
				return null;
			}
			if ($i === $last) {
				return $child;
			}
			if (! $child instanceof self) {
				return null;
			}
			$current = $child;
		}

		return null;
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
