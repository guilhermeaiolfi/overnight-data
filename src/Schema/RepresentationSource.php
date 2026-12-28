<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use function ON\Data\Record\fieldValuesEqual;
use ON\Data\Schema\Exception\InvalidSchemaException;

/**
 * Schema fields grouped by originating record (one collection + source path).
 *
 * {@see getFields()} is the only inventory: every path on this record.
 * {@see getBinding()} is a lookup of the first path for a collection field.
 *
 * A keyed item can have no selected fields. Its identity comes from the fetch.
 *
 * Prefer {@see RepresentationSchema::getSources()} for the memoized list; this factory
 * remains for one-off derivation.
 */
final class RepresentationSource
{
	/** @var list<string> */
	private array $path;
	/** @var list<FieldNode> */
	private array $fields;

	/**
	 * Schema paths for {@see CollectionInterface::getPrimaryKey()}, in that order.
	 * A missing binding is a null slot — identity is incomplete.
	 *
	 * @var list<string|null>
	 */
	private array $primaryKeyPaths = [];

	/**
	 * @param list<string> $path
	 * @param list<FieldNode> $fields
	 */
	public function __construct(
		array $path,
		private CollectionInterface $collection,
		array $fields,
	) {
		$collection->assertBuilt('RepresentationSource');
		$this->path = array_values($path);
		$this->fields = array_values($fields);

		foreach ($collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [] as $fieldName) {
			$this->primaryKeyPaths[] = $this->getBinding($fieldName)?->getPath();
		}
	}

	/**
	 * @return list<string>
	 */
	public function getPath(): array
	{
		return $this->path;
	}

	/** @return list<string>|null */
	public function getSelectionPath(): ?array
	{
		return $this->fields === [] ? null : $this->fields[0]->getSelectionPath();
	}

	/** @return list<RelationInterface> */
	public function getSourceLinks(): array
	{
		foreach ($this->fields as $field) {
			$links = $field->getSourceLinks();
			if ($links !== []) {
				return $links;
			}
		}

		return [];
	}

	public function getPathKey(): string
	{
		return FieldNode::sourcePathKey($this->path);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	/**
	 * @return list<FieldNode>
	 */
	public function getFields(): array
	{
		return $this->fields;
	}

	/** The record represented by this object, even when the item starts on another record. */
	public function isRepresented(): bool
	{
		return $this->getSelectionPath() === [];
	}

	/** A related record reached from the represented record by a flat selection. */
	public function isFlat(): bool
	{
		$path = $this->getSelectionPath();

		return $path !== null && $path !== [];
	}

	/**
	 * Read-only paths can identify the record, but cannot supply a write.
	 *
	 * @param array<array-key, mixed> $properties
	 * @return array<string, mixed>
	 */
	public function writeValues(array $properties): array
	{
		$collection = $this->getCollection();
		$identity = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$values = [];
		foreach ($this->getFields() as $field) {
			$path = $field->getPath();
			$name = $field->getFieldName();
			if (! array_key_exists($path, $properties)
				|| (! $field->isWritable() && ! in_array($name, $identity, true))) {
				continue;
			}

			$value = $properties[$path];
			if (array_key_exists($name, $values) && ! fieldValuesEqual($values[$name], $value)) {
				throw new InvalidArgumentException("Projection aliases disagree on field '{$name}' of '{$collection->getName()}'.");
			}
			$values[$name] = $value;
		}

		return $values;
	}

	public function hasField(string $fieldName): bool
	{
		return $this->getBinding($fieldName) instanceof FieldNode;
	}

	/**
	 * First path of this collection field on this source.
	 */
	public function getBinding(string $fieldName): ?FieldNode
	{
		foreach ($this->fields as $field) {
			if ($field->getFieldName() === $fieldName) {
				return $field;
			}
		}

		return null;
	}

	public function getFieldPath(string $fieldName): ?string
	{
		return $this->getBinding($fieldName)?->getPath();
	}

	/**
	 * Schema paths for primary-key fields, in collection PK order.
	 *
	 * @return list<string|null>
	 */
	public function getPrimaryKeyPaths(): array
	{
		return $this->primaryKeyPaths;
	}

	/**
	 * @return list<RepresentationSource>
	 */
	public static function fromRepresentationSchema(RepresentationSchema $schema): array
	{
		$fieldsByPath = [];
		$linksByPath = [];
		foreach ($schema->getFields() as $field) {
			$key = $field->getSourcePathKey();
			if (isset($fieldsByPath[$key])) {
				$first = $fieldsByPath[$key][0];
				if ($first->getCollection() !== $field->getCollection()) {
					throw new InvalidSchemaException("Conflicting source collections at path '{$key}'.");
				}
				$links = $field->getSourceLinks();
				if ($links !== []) {
					if (isset($linksByPath[$key]) && $linksByPath[$key] !== $links) {
						throw new InvalidSchemaException("Conflicting structural links at path '{$key}'.");
					}
					$linksByPath[$key] = $links;
				}
			} elseif ($field->getSourceLinks() !== []) {
				$linksByPath[$key] = $field->getSourceLinks();
			}
			$fieldsByPath[$key][] = $field;
		}

		$sources = [];
		foreach ($fieldsByPath as $fields) {
			$sources[] = new self($fields[0]->getSourcePath(), $fields[0]->getCollection(), $fields);
		}

		// A keyed item is a source even when none of its fields were selected.
		// Its identity comes from the loader and has no property on the destination.
		if ($schema->getRepresentedPath() !== []) {
			$item = $schema->getOrigin()->getRelationPath()->resolveStep(0)->target;
			if (isset($fieldsByPath[''])) {
				if ($fieldsByPath[''][0]->getCollection() !== $item) {
					throw new InvalidSchemaException("Conflicting item source collection at path ''.");
				}
			} elseif ($item->hasPrimaryKey()) {
				$sources[] = new self([], $item, []);
			}
		}

		return $sources;
	}
}
