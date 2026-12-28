<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Schema\Exception\InvalidSchemaException;

/**
 * Resolved immutable PHP computed value node.
 *
 * Holds the {@see Computed} instance along with its bound private logical input
 * dependencies and, when writable, its bound declared output fields.
 */
final readonly class ComputedNode implements ValueNodeInterface
{
	/**
	 * @param array<string, FieldNode> $inputs Private input bindings keyed by evaluator input name.
	 * @param array<string, FieldNode> $outputs Bound logical output targets keyed by logical field spec.
	 */
	public function __construct(
		private string $path,
		private Computed $computed,
		private array $inputs,
		private array $outputs = [],
		private bool $writable = false,
	) {
		if ($path === '') {
			throw new InvalidSchemaException('Representation computed schema path cannot be empty.');
		}
		if ($writable && $outputs === []) {
			throw new InvalidSchemaException("Writable computed '{$path}' must declare at least one output field.");
		}
		if (! $writable && $outputs !== []) {
			throw new InvalidSchemaException("Read-only computed '{$path}' cannot declare output fields.");
		}
	}

	/** @internal */
	public function sameBinding(self $other): bool
	{
		return $this->computed === $other->computed
			&& $this->path === $other->path
			&& $this->writable === $other->writable
			&& self::sameFields($this->inputs, $other->inputs)
			&& self::sameFields($this->outputs, $other->outputs);
	}

	/**
	 * @param array<string, FieldNode> $left
	 * @param array<string, FieldNode> $right
	 */
	private static function sameFields(array $left, array $right): bool
	{
		if (array_keys($left) !== array_keys($right)) {
			return false;
		}
		foreach ($left as $key => $field) {
			if (! $field->sameBinding($right[$key])) {
				return false;
			}
		}

		return true;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function getComputed(): Computed
	{
		return $this->computed;
	}

	/** @return array<string, FieldNode> */
	public function getInputs(): array
	{
		return $this->inputs;
	}

	/** @return array<string, FieldNode> */
	public function getOutputs(): array
	{
		return $this->outputs;
	}

	public function isPublic(): bool
	{
		return true;
	}

	public function requiresAssembly(): bool
	{
		return true;
	}

	public function isWritable(): bool
	{
		return $this->writable;
	}

	public function isReadOnly(): bool
	{
		return ! $this->writable;
	}

	/** @return iterable<FieldNode> */
	public function inputFields(): iterable
	{
		return array_values($this->inputs);
	}

	/** @param array<string, mixed> $values */
	public function evaluate(array $values): mixed
	{
		return $this->computed->get($values);
	}

	/**
	 * Decompose an edited value into validated logical field assignments keyed by declared output spec.
	 *
	 * @return array<string, mixed>
	 */
	public function decompose(mixed $value): array
	{
		if (! $this->writable) {
			throw new InvalidSchemaException("Computed '{$this->path}' is read-only.");
		}

		/** @var callable(mixed): mixed $setter */
		$setter = [$this->computed, 'set'];
		$assignments = $setter($value);
		if (! is_array($assignments)) {
			throw new InvalidSchemaException("Setter on computed '{$this->path}' must return an array of logical field assignments.");
		}

		foreach ($assignments as $field => $_) {
			if (! is_string($field) || ! isset($this->outputs[$field])) {
				$name = (string) $field;

				throw new InvalidSchemaException("Setter on computed '{$this->path}' returned undeclared output '{$name}'.");
			}
		}

		/** @var array<string, mixed> $assignments */
		return $assignments;
	}
}
