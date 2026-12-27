<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use Closure;
use ON\Data\Mapper\MappingNode;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordRead;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;

/**
 * Mapping metadata for one item. Managed reads bind directly to the source records.
 * External producers can supply logical field maps instead.
 * Source keys match the item's schema. Children follow the public relation order.
 */
final class FetchedRow
{
	/**
	 * @param array<int|string, Record|array<string, mixed>> $sources Logical fields by structural source key.
	 * @param array<string, self|list<self>|null> $relations
	 * @param array<string, RelationLoadKnowledge> $coverage
	 */
	public function __construct(
		public readonly array $sources,
		public readonly array $relations = [],
		public ?object $object = null,
		public readonly array $coverage = [],
		public readonly array $computed = [],
		public readonly ?array $fieldBindings = null,
	) {
		foreach ($relations as $path => $_) {
			if (! ($coverage[$path] ?? null) instanceof RelationLoadKnowledge) {
				throw new RuntimeException("Fetched relation '{$path}' requires explicit load coverage.");
			}
		}
	}

	/** @internal Resolve logical input from an external producer. */
	public function resolve(RecordRead $read, RepresentationSchema $schema): self
	{
		$records = self::resolveSources($read, $schema, $this->sources);
		$relations = [];
		foreach ($this->relations as $path => $children) {
			$related = $schema->getRelation($path)->getRelatedSchema();
			$relations[$path] = is_array($children)
				? array_map(static fn (self $child) => $child->resolve($read, $related), $children)
				: $children?->resolve($read, $related);
		}

		$bindings = self::observedBindings($read, $schema, $this->sources);
		if ($this->fieldBindings !== null) {
			$bindings = array_intersect_key($bindings, $this->fieldBindings);
		}

		return new self($records, $relations, $this->object, $this->coverage, $this->computed, $bindings);
	}

	/** @internal Use row-local fields when available. Assembled records can span several input rows. */
	public static function observedBindings(RecordRead $read, RepresentationSchema $schema, array $sources): array
	{
		$bindings = $schema->fieldBindings();
		foreach ($bindings as $path => [$key, $field]) {
			$source = $sources[$key] ?? null;
			if ($source === null) {
				// An absent optional join projects null.
				continue;
			}
			if ($source instanceof Record ? ! $read->has($source, $field) : ! array_key_exists($field, $source)) {
				unset($bindings[$path]);
			}
		}

		return $bindings;
	}

	/** @return array<int|string, Record> */
	public static function resolveSources(RecordRead $read, RepresentationSchema $schema, array $sources): array
	{
		$records = [];
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$fields = $sources[$key] ?? [];
			if ($fields instanceof Record) {
				$records[$key] = $fields;

				continue;
			}
			$collection = $source->getCollection();
			if ($collection->hasPrimaryKey() && extractKeyTuple($collection->getPrimaryKey(), $fields) !== null) {
				$records[$key] = $read->add($collection, $fields);

				continue;
			}
			$required = ! $source->isFlat();
			foreach ($source->getFields() as $field) {
				if (! $field->shouldSkipWhenMissing() || isset($fields[$field->getFieldName()])) {
					$required = true;

					break;
				}
			}
			if ($required) {
				throw new RuntimeException("Writable result for '{$collection->getName()}' is missing primary key identity.");
			}
		}

		return $records;
	}

	/**
	 * Capture each object before its parent constructor can reorder the children.
	 * Keep literal aliases intact, including names containing dots.
	 *
	 * @param list<self> $rows
	 */
	public static function bindMapping(array &$rows, bool $single): Closure
	{
		return static function (MappingNode $node, object $object) use (&$rows, $single): void {
			$segments = [];
			while (($parent = $node->getParent()) !== null) {
				$segments[] = $node->getName();
				$node = $parent;
			}
			$item = $single ? $rows[0] : $rows;
			foreach (array_reverse($segments) as $key) {
				$item = $item instanceof self ? ($item->relations[$key] ?? null) : ($item[$key] ?? null);
				if ($item === null) {
					return;
				}
			}
			if ($item instanceof self) {
				$item->object = $object;
			}
		};
	}

	/**
	 * Match by instance within this parent and relation. A constructor can change
	 * keys or order, but cannot invent a source or move one from another owner.
	 *
	 * @return array<array-key, self>
	 */
	public function childrenFor(string $path, array $items): array
	{
		$byObject = [];
		foreach ($this->relations[$path] ?? [] as $child) {
			if ($child->object === null || isset($byObject[spl_object_id($child->object)])) {
				throw new RuntimeException("Writable relation '{$path}' needs distinct objects for different fetched sources.");
			}
			$byObject[spl_object_id($child->object)] = $child;
		}
		if (count($items) !== count($byObject)) {
			throw new RuntimeException("Writable relation '{$path}' must retain all mapped items.");
		}
		$ordered = [];
		foreach ($items as $key => $object) {
			if (! is_object($object) || ! isset($byObject[spl_object_id($object)])) {
				throw new RuntimeException("Writable relation '{$path}' must retain each mapped object exactly once.");
			}
			$id = spl_object_id($object);
			$ordered[$key] = $byObject[$id];
			unset($byObject[$id]);
		}

		return $ordered;
	}

	/**
	 * Direct executor results use selection aliases and need no relation assembly.
	 * @param array<string, mixed> $row
	 */
	public static function fromFlat(RepresentationSchema $schema, array $row, ?object $object = null, ?RecordRead $read = null): self
	{
		[$sources, $computed, $bindings] = self::extractFlat($schema, $row);

		if ($read === null) {
			return new self($sources, object: $object, computed: $computed, fieldBindings: $bindings);
		}
		$records = self::resolveSources($read, $schema, $sources);

		return new self($records, object: $object, computed: $computed, fieldBindings: $bindings);
	}

	/**
	 * Extract logical source fields and expressions from a flat executor row.
	 *
	 * @internal
	 * @param array<string, mixed> $row
	 * @return array{array<int|string, array<string, mixed>>, array<string, mixed>, array<string, array{int|string, string}>}
	 */
	public static function extractFlat(RepresentationSchema $schema, array $row): array
	{
		$sources = [];
		$bindings = $schema->fieldBindings();
		foreach ($schema->getSources() as $source) {
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (array_key_exists($path, $row)) {
					self::capture($sources, $field, $row[$path]);
				} else {
					unset($bindings[$path]);
				}
			}
		}

		$computed = [];
		foreach ($schema->getExpressions() as $expression) {
			$path = $expression->getPath();
			if (array_key_exists($path, $row)) {
				$computed[$path] = $row[$path];
			}
		}

		return [$sources, $computed, $bindings];
	}

	/** @internal Keep a single value even when several output paths select the same field. */
	public static function capture(array &$sources, FieldNode $field, mixed $value): void
	{
		$key = $field->getSourcePathKey();
		$name = $field->getFieldName();
		if (isset($sources[$key]) && array_key_exists($name, $sources[$key])) {
			$previous = $sources[$key][$name];
			if ($previous !== $value && ! (is_object($previous) && is_object($value) && $previous == $value)) {
				throw new RuntimeException("Projection aliases disagree on field '{$name}' of '{$field->getCollectionName()}'.");
			}
		}
		$sources[$key][$name] = $value;
	}
}
