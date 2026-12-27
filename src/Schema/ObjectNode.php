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
