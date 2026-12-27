<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Field\FieldInterface;

/**
 * Base class for application-defined PHP computed values.
 *
 * Subclasses declare their output name, logical input dependencies, and read
 * evaluator ({@see get()}). Defining a public `set(mixed $value): array` method
 * on the concrete subclass makes the computation writable; its presence and
 * signature are validated once at compilation time.
 */
abstract readonly class Computed implements SelectionInterface
{
	abstract public function name(): string;

	/**
	 * Logical input fields required to compute this value.
	 * Either a list of field specs (`['firstName', 'lastName']`) or a map of
	 * evaluator input keys to field specs (`['units' => 'quantity', 'price' => 'price']`).
	 *
	 * @return list<string|FieldInterface>|array<string, string|FieldInterface>
	 */
	abstract public function inputs(): array;

	/** @param array<string, mixed> $values Canonical PHP values keyed by the declared input names. */
	abstract public function get(array $values): mixed;

	/**
	 * Logical fields that an optional `set()` method is allowed to assign.
	 * Defaults to the logical field specs declared in {@see inputs()}.
	 *
	 * @return list<string|FieldInterface>
	 */
	public function outputs(): array
	{
		return array_values($this->inputs());
	}

	final public function compile(SelectionContext $context): array
	{
		return [$context->computed($this)];
	}
}
