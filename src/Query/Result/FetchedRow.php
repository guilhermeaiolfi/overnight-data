<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use Closure;
use ON\Data\Mapper\MappingNode;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\ReadBatch;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use RuntimeException;

/**
 * Canonical values for one result item, captured before object mapping.
 * Source keys match the item's schema. Children follow the public relation order.
 */
final class FetchedRow
{
	/** @var array<int|string, int> Structural source key to this read's record slot. */
	private array $slots = [];

	/**
	 * @param array<int|string, array<string, mixed>> $sources Logical fields by structural source key.
	 * @param array<string, self|list<self>|null> $relations
	 * @param array<string, RelationLoadKnowledge> $coverage
	 */
	public function __construct(
		public readonly array $sources,
		public readonly array $relations = [],
		public ?object $object = null,
		public readonly array $coverage = [],
	) {
		foreach ($relations as $path => $_) {
			if (! ($coverage[$path] ?? null) instanceof RelationLoadKnowledge) {
				throw new RuntimeException("Fetched relation '{$path}' requires explicit load coverage.");
			}
		}
	}

	/** Include selected sources even when the destination omits a child property. */
	public function stage(ReadBatch $batch, RepresentationSchema $schema): void
	{
		$this->slots = [];
		foreach ($schema->getSources() as $source) {
			$key = $source->getPathKey();
			$fields = $this->sources[$key] ?? [];
			$collection = $source->getCollection();
			if ($collection->hasPrimaryKey() && extractKeyTuple($collection->getPrimaryKey(), $fields) !== null) {
				$this->slots[$key] = $batch->add($collection, $fields);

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
		foreach ($this->relations as $path => $children) {
			if ($children === null || $children === []) {
				continue;
			}
			$childSchema = $schema->getRelation($path)->getRelatedSchema();
			foreach ($children instanceof self ? [$children] : $children as $child) {
				$child->stage($batch, $childSchema);
			}
		}
	}

	/** @param list<Record> $records */
	public function record(int|string $key, array $records): ?Record
	{
		return isset($this->slots[$key]) ? $records[$this->slots[$key]] : null;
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
	public static function fromFlat(RepresentationSchema $schema, array $row, ?object $object = null): self
	{
		$sources = [];
		foreach ($schema->getSources() as $source) {
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				if (array_key_exists($path, $row)) {
					self::capture($sources, $field, $row[$path]);
				}
			}
		}

		return new self($sources, object: $object);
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
