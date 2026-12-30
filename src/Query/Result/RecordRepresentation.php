<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use function array_key_exists;
use function array_replace;
use function count;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\ImmutableValue;
use OutOfBoundsException;

/**
 * Immutable projection view for one occurrence of a {@see Record}.
 *
 * Holds observed field bindings (structurally shared with {@see RepresentationSchema::getFields()}
 * on complete rows), source records by path key, SQL expressions / confirmed computations, and
 * occurrence-specific relation slices without mutating or attaching WeakMaps to {@see Record}.
 */
final readonly class RecordRepresentation
{
	/** @var array<string, mixed> */
	private array $values;

	/**
	 * @param array<string, FieldNode> $fields
	 * @param array<int|string, Record> $sources
	 * @param array<string, mixed> $values
	 * @param array<string, RelationBinding> $relations
	 */
	public function __construct(
		private RepresentationSchema $schema,
		private Record $rootRecord,
		private array $fields = [],
		private array $sources = [],
		array $values = [],
		private array $relations = [],
	) {
		$isolated = [];
		foreach ($values as $path => $value) {
			$isolated[$path] = $value instanceof ConfirmedComputation ? $value : ImmutableValue::isolate($value);
		}
		$this->values = $isolated;
	}

	public function getSchema(): RepresentationSchema
	{
		return $this->schema;
	}

	public function getRootRecord(): Record
	{
		return $this->rootRecord;
	}

	public function has(string $path): bool
	{
		if (isset($this->fields[$path])) {
			$field = $this->fields[$path];
			$source = $this->sources[$field->getSourcePathKey()] ?? null;

			// A selected optional join can have no source record and projects null.
			return $source === null || $source->has($field->getFieldName());
		}
		if (array_key_exists($path, $this->values)) {
			return true;
		}

		return isset($this->relations[$path]);
	}

	public function get(string $path): mixed
	{
		if (isset($this->fields[$path])) {
			$field = $this->fields[$path];

			// A selected optional join can have no source record.
			return ($this->sources[$field->getSourcePathKey()] ?? null)?->get($field->getFieldName());
		}
		if (array_key_exists($path, $this->values)) {
			$value = $this->values[$path];

			return $value instanceof ConfirmedComputation ? $value->value() : $value;
		}
		if (isset($this->relations[$path])) {
			return $this->relations[$path]->getValue();
		}

		throw new OutOfBoundsException("Path '{$path}' is not loaded in this representation.");
	}

	public function getSource(int|string $key): ?Record
	{
		return $this->sources[$key] ?? null;
	}

	public function getSourceFor(string $path): ?Record
	{
		if (isset($this->fields[$path])) {
			return $this->sources[$this->fields[$path]->getSourcePathKey()] ?? null;
		}

		return $this->sources[$path] ?? null;
	}

	public function getRelation(string $path): ?RelationBinding
	{
		return $this->relations[$path] ?? null;
	}

	/** @return array<string, RelationBinding> */
	public function getRelations(): array
	{
		return $this->relations;
	}

	/**
	 * @internal
	 * @return array<string, FieldNode>
	 */
	public function getFields(): array
	{
		return $this->fields;
	}

	/**
	 * @internal
	 * @return array<int|string, Record>
	 */
	public function getSources(): array
	{
		return $this->sources;
	}

	/**
	 * @internal
	 * @return array<string, mixed>
	 */
	public function getValues(): array
	{
		return $this->values;
	}

	/**
	 * @internal
	 * @param array<string, FieldNode> $fields
	 * @param array<string, mixed> $values
	 * @param array<string, RelationBinding>|null $relations
	 */
	public function withBindings(
		array $fields = [],
		array $values = [],
		?array $relations = null,
		?RepresentationSchema $schema = null,
	): self {
		$nextSchema = $schema ?? $this->schema;
		$nextFields = $fields === [] ? $this->fields : ($this->fields + $fields);
		$nextValues = $values === [] ? $this->values : array_replace($this->values, $values);
		$nextRelations = $relations ?? $this->relations;
		if (
			$nextSchema === $this->schema
			&& $nextFields === $this->fields
			&& $nextValues === $this->values
			&& self::sameRelations($this->relations, $nextRelations)
		) {
			return $this;
		}

		return new self($nextSchema, $this->rootRecord, $nextFields, $this->sources, $nextValues, $nextRelations);
	}

	/**
	 * @param array<string, RelationBinding> $left
	 * @param array<string, RelationBinding> $right
	 */
	private static function sameRelations(array $left, array $right): bool
	{
		if (count($left) !== count($right)) {
			return false;
		}
		foreach ($left as $path => $binding) {
			if (! isset($right[$path]) || ! $binding->equals($right[$path])) {
				return false;
			}
		}

		return true;
	}
}
