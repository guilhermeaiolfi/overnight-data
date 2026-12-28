<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use function array_key_exists;
use function array_replace;
use ON\Data\Record\Record;
use ON\Data\Record\RecordContextInterface;
use OutOfBoundsException;

/**
 * Immutable contextual projection binding for one occurrence of a Record.
 *
 * Implements {@see RecordContextInterface} for {@see Record::has()} / {@see Record::get()}
 * without leaking projection semantics into {@see Record} and without holding a reference
 * to its WeakMap owner.
 */
final readonly class ProjectionContext implements RecordContextInterface
{
	/**
	 * @param array<string, array{int|string, string}> $fields
	 * @param array<int|string, Record> $sources
	 * @param array<string, mixed> $values
	 * @param array<string, array<string, mixed>> $relations
	 */
	public function __construct(
		private array $fields = [],
		private array $sources = [],
		private array $values = [],
		private array $relations = [],
	) {
	}

	public function has(string $path): bool
	{
		if (isset($this->fields[$path])) {
			[$key, $name] = $this->fields[$path];
			$source = $this->sources[$key] ?? null;

			// A selected optional join can have no source record and projects null.
			return $source === null || $source->has($name);
		}
		if (array_key_exists($path, $this->values)) {
			return true;
		}

		return isset($this->relations[$path]);
	}

	public function get(string $path): mixed
	{
		if (isset($this->fields[$path])) {
			[$key, $name] = $this->fields[$path];

			// A selected optional join can have no source record.
			return ($this->sources[$key] ?? null)?->get($name);
		}
		if (array_key_exists($path, $this->values)) {
			$value = $this->values[$path];

			return $value instanceof ConfirmedComputation ? $value->value() : $value;
		}
		if (isset($this->relations[$path])) {
			$relation = $this->relations[$path];

			return $relation['singular'] ? ($relation['members'][0] ?? null) : $relation['members'];
		}

		throw new OutOfBoundsException("Path '{$path}' is not loaded in this context.");
	}

	/** @return array<string, array{int|string, string}> */
	public function fields(): array
	{
		return $this->fields;
	}

	/** @return array<int|string, Record> */
	public function sources(): array
	{
		return $this->sources;
	}

	public function source(int|string $key): ?Record
	{
		return $this->sources[$key] ?? null;
	}

	/** @return array<string, mixed> */
	public function values(): array
	{
		return $this->values;
	}

	/** @return array<string, array<string, mixed>> */
	public function relations(): array
	{
		return $this->relations;
	}

	/** @return array<string, mixed>|null */
	public function relation(string $path): ?array
	{
		return $this->relations[$path] ?? null;
	}

	public function sameBindings(self $other): bool
	{
		return $this->fields === $other->fields
			&& $this->sources === $other->sources
			&& $this->values === $other->values
			&& $this->relations === $other->relations;
	}

	/**
	 * @param array<string, array{int|string, string}> $fields
	 * @param array<string, mixed> $values
	 * @param array<string, array<string, mixed>>|null $relations
	 */
	public function withBindings(array $fields = [], array $values = [], ?array $relations = null): self
	{
		$nextFields = $fields === [] ? $this->fields : ($this->fields + $fields);
		$nextValues = $values === [] ? $this->values : array_replace($this->values, $values);
		$nextRelations = $relations ?? $this->relations;
		if ($nextFields === $this->fields && $nextValues === $this->values && $nextRelations === $this->relations) {
			return $this;
		}

		return new self($nextFields, $this->sources, $nextValues, $nextRelations);
	}
}
