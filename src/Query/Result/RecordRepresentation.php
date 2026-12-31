<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use function array_key_exists;
use function array_map;
use function array_replace;
use Closure;
use function count;
use InvalidArgumentException;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use OutOfBoundsException;

/**
 * Immutable projection view for one occurrence of a {@see Record}.
 *
 * Holds observed field bindings (structurally shared with {@see RepresentationSchema::getFields()}
 * on complete rows), source records by path key, materialized PHP fields, expressions, computations, and
 * occurrence-specific relation slices without mutating or attaching WeakMaps to {@see Record}.
 */
final readonly class RecordRepresentation
{
	/**
	 * @param array<string, FieldNode> $fields
	 * @param array<int|string, Record> $sources
	 * @param array<string, mixed> $values
	 * @param array<string, RelationBinding> $relations
	 * @param array<string, mixed> $defaults Initial properties with no loaded value.
	 * @param array<string, array<string, mixed>> $outputs Partial computed outputs.
	 */
	public function __construct(
		private RepresentationSchema $schema,
		private Record $rootRecord,
		private array $fields = [],
		private array $sources = [],
		private array $values = [],
		private array $relations = [],
		private array $defaults = [],
		private array $outputs = [],
	) {
	}

	/**
	 * @param array<string, mixed> $confirmedRow
	 * @param array<array-key, mixed> $properties
	 */
	public static function fromRow(RepresentationSchema $schema, Record $record, array $confirmedRow, array $properties): self
	{
		$key = $schema->getRepresentedSourceKey();
		if ($confirmedRow === []) {
			return new self($schema, $record, sources: [$key => $record]);
		}

		// A manually supplied DTO can already contain edits relative to this confirmed row.
		$values = $fieldBindings = [];
		foreach ($schema->getFields(public: true) as $path => $field) {
			$fieldName = $field->getFieldName();
			if ($field->getSourcePathKey() === $key && array_key_exists($fieldName, $confirmedRow)) {
				$fieldBindings[$path] = $field;
				$values[$path] = $confirmedRow[$fieldName];
			}
		}
		foreach ($schema->getComputedNodes() as $computed) {
			$inputs = [];
			$missing = [];
			foreach ($computed->getInputs() as $inputName => $inputField) {
				$fieldName = $inputField->getFieldName();
				if ($inputField->getSourcePathKey() !== $key || ! array_key_exists($fieldName, $confirmedRow)) {
					$missing[] = $inputName;

					continue;
				}
				$inputs[$inputName] = $confirmedRow[$fieldName];
			}
			$path = $computed->getPath();
			if ($missing !== []) {
				if ($computed->isWritable() && array_key_exists($path, $properties)) {
					throw new InvalidArgumentException("Missing confirmed inputs for '{$path}': " . implode(', ', $missing) . '.');
				}

				continue;
			}
			$values[$path] = $computed->evaluate($inputs);
		}

		return new self($schema, $record, $fieldBindings, [$key => $record], $values);
	}

	public function getOccurrence(): ?Record
	{
		return $this->schema->getRepresentedPath() === [] ? null : $this->getSource('');
	}

	/** @return array<string, mixed> */
	public function getDefaults(): array
	{
		return $this->defaults;
	}

	/** @return array<string, array<string, mixed>> */
	public function getOutputs(): array
	{
		return $this->outputs;
	}

	/** @return array<string, array<string, mixed>> */
	public function getRelationBaselines(): array
	{
		return array_map(static fn (RelationBinding $binding): array => $binding->getObservation(), $this->relations);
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
		if (array_key_exists($path, $this->values)) {
			return true;
		}

		return isset($this->relations[$path]);
	}

	public function get(string $path): mixed
	{
		if (array_key_exists($path, $this->values)) {
			return $this->values[$path];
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

	/**
	 * A flat field binds to the row that supplied its value. Edits target that
	 * identity even if the relation path later leads to a different row.
	 */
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
	 * @internal Rebind all source and relation records to their canonical store versions without changing baselines.
	 * @param Closure(Record): Record $resolve
	 */
	public function rebindRecords(Closure $resolve): self
	{
		return $this->withBindings(
			relations: $this->relations === [] ? null : array_map(
				static fn (RelationBinding $binding): RelationBinding => $binding->rebind($resolve),
				$this->relations,
			),
			sources: array_map($resolve, $this->sources),
		);
	}

	/**
	 * @internal
	 * @param array<string, FieldNode> $fields
	 * @param array<string, mixed> $values
	 * @param array<string, RelationBinding>|null $relations
	 * @param array<int|string, Record>|null $sources
	 * @param array<string, mixed>|null $defaults
	 * @param array<string, array<string, mixed>>|null $outputs
	 */
	public function withBindings(
		array $fields = [],
		array $values = [],
		?array $relations = null,
		?RepresentationSchema $schema = null,
		?array $sources = null,
		?array $defaults = null,
		?array $outputs = null,
	): self {
		$nextSchema = $schema ?? $this->schema;
		$nextFields = $fields === [] ? $this->fields : ($this->fields + $fields);
		$nextValues = $values === [] ? $this->values : array_replace($this->values, $values);
		$nextRelations = $relations ?? $this->relations;
		$sources ??= $this->sources;
		$defaults ??= $this->defaults;
		$outputs ??= $this->outputs;
		if (
			$sources === $this->sources
			&& $defaults === $this->defaults
			&& $outputs === $this->outputs
			&& $nextSchema === $this->schema
			&& $nextFields === $this->fields
			&& $nextValues === $this->values
			&& self::sameRelations($this->relations, $nextRelations)
		) {
			return $this;
		}

		return new self(
			$nextSchema,
			$sources[$nextSchema->getRepresentedSourceKey()] ?? $this->rootRecord,
			$nextFields,
			$sources,
			$nextValues,
			$nextRelations,
			array_diff_key($defaults, $nextValues),
			$outputs,
		);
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
