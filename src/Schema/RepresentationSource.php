<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;

/**
 * Schema fields grouped by originating record (one collection + source path).
 *
 * {@see getFields()} is the only inventory: every path on this record.
 * {@see getBinding()} is a lookup of the first path for a collection field.
 *
 * Carries only structure. External per-source identities for adoption are
 * supplied by the ORM identity maps.
 *
 * Prefer {@see RepresentationSchema::getSources()} for the memoized list; this factory
 * remains for one-off derivation.
 */
final class RepresentationSource
{
	/** @var list<string>|RelationInterface */
	private array|RelationInterface $path;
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
	 * @param list<string>|RelationInterface $path
	 * @param list<FieldNode> $fields
	 */
	public function __construct(
		array|RelationInterface $path,
		private CollectionInterface $collection,
		array $fields,
	) {
		$collection->assertBuilt('RepresentationSource');
		$this->path = is_array($path) ? array_values($path) : $path;
		$this->fields = array_values($fields);

		foreach ($this->collection->getPrimaryKey() as $fieldName) {
			$this->primaryKeyPaths[] = $this->getBinding($fieldName)?->getPath();
		}
	}

	/**
	 * @return list<string>|RelationInterface
	 */
	public function getPath(): array|RelationInterface
	{
		return $this->path;
	}

	public function getPathKey(): string|int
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

	public function isRoot(): bool
	{
		return $this->path === [];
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
		foreach ($schema->getFields() as $field) {
			$fieldsByPath[$field->getSourcePathKey()][] = $field;
		}

		$sources = [];
		foreach ($fieldsByPath as $fields) {
			$sources[] = new self($fields[0]->getSourcePath(), $fields[0]->getCollection(), $fields);
		}

		return $sources;
	}
}
