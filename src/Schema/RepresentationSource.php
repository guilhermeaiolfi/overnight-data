<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Schema\Exception\InvalidSchemaException;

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
	/** @return list<string> The destination is local. Earlier records are identified by their role. */
	public static function pathForStep(RelationPath $relation, int $index): array
	{
		if (! isset($relation->steps[$index])) {
			throw new InvalidSchemaException("Unknown relation step '{$index}'.");
		}

		return $index === array_key_last($relation->steps) ? [] : ['@' . $index];
	}

	/** @param list<string> $path */
	public static function isIntermediate(RelationPath $relation, array $path): bool
	{
		for ($i = 0; $i < count($relation->steps) - 1; ++$i) {
			if (self::pathForStep($relation, $i) === $path) {
				return true;
			}
		}

		return false;
	}

	/** @var list<string> */
	private array $path;
	/** @var list<RepresentationFieldSchema> */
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
	 * @param list<RepresentationFieldSchema> $fields
	 */
	public function __construct(
		array $path,
		private CollectionInterface $collection,
		array $fields,
	) {
		$collection->assertBuilt('RepresentationSource');
		$this->path = array_values($path);
		$this->fields = array_values($fields);

		foreach ($this->collection->getPrimaryKey() as $fieldName) {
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

	public function getPathKey(): string
	{
		return RepresentationFieldSchema::sourcePathKey($this->path);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	/**
	 * @return list<RepresentationFieldSchema>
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
		return $this->getBinding($fieldName) instanceof RepresentationFieldSchema;
	}

	/**
	 * First path of this collection field on this source.
	 */
	public function getBinding(string $fieldName): ?RepresentationFieldSchema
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
		/** @var array<string, list<RepresentationFieldSchema>> $fieldsByPath */
		$fieldsByPath = [];
		/** @var array<string, list<string>> $pathsByKey */
		$pathsByKey = [];
		/** @var array<string, CollectionInterface> $collectionsByKey */
		$collectionsByKey = [];

		foreach ($schema->getFields() as $field) {
			$key = $field->getSourcePathKey();
			$fieldsByPath[$key][] = $field;
			$pathsByKey[$key] ??= $field->getSourcePath();
			$collectionsByKey[$key] ??= $field->getCollection();
		}

		$sources = [];
		foreach ($fieldsByPath as $key => $fields) {
			$sources[] = new self($pathsByKey[$key], $collectionsByKey[$key], $fields);
		}

		return $sources;
	}
}
