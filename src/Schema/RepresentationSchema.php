<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

/**
 * Path + persistence provenance graph for one representation shape: a root
 * collection and an ordered tree of named nodes.
 *
 * Nested relations and flat `sourcePath` fields live on the same graph.
 * Attach binds {@see getSources()} then walks {@see getRelations()}.
 *
 * Query assemble uses {@see getPublicScalarPaths()} as the path spine when a
 * fetch schema is compiled for row assemble (Public fields + expressions;
 * Implicit paths excluded).
 *
 * Durable model compiled from queries or built manually; consumed by Session
 * sync/adoption and by Query assemble. Lives outside ORM so Query assemble can
 * depend on it without importing ORM (fetch still uses LoadBranch; selections
 * stay on SelectionList).
 */
final class RepresentationSchema
{
	/** @var array<string, RepresentationNode> */
	private array $nodes = [];
	/** @var array<string, RepresentationNode> Bound leaves indexed by full public path, only for grouped schemas. */
	private ?array $leaves = null;
	private CollectionInterface $collection;
	private bool $sealed = false;
	/** @var list<RepresentationSource>|null */
	private ?array $sourcesCache = null;
	private bool $readOnly = false;

	public function __construct(
		CollectionInterface|RootNode $collection,
	) {
		$this->collection = $collection instanceof RootNode ? $collection->collection : $collection;
		$this->collection->assertBuilt('RepresentationSchema');
		if ($collection instanceof RootNode) {
			$this->bindChildren($collection->children);
		}
	}

	/** @param array<string, FieldNode|ObjectNode|CollectionNode|ComputedNode> $children */
	private function bindChildren(array $children, ?RelationOrigin $origin = null): void
	{
		foreach ($children as $path => $node) {
			if ($node instanceof CollectionNode) {
				$relation = $node->relation;
				$childOrigin = new RelationOrigin($relation);
				$items = new self($childOrigin->resultCollection());
				$items->bindChildren($node->children, $childOrigin);
				$this->addRelation(new RepresentationRelationSchema(
					$path,
					$this->collection,
					$relation->getName(),
					$items,
					origin: $childOrigin,
				));
			} elseif ($node instanceof ObjectNode) {
				$this->addObject($node->named($path), $origin);
			} elseif ($node instanceof FieldNode) {
				$this->addField($node->bind($this->collection, $origin, $path));
			} else {
				if ($node->getPath() !== $path) {
					throw new InvalidSchemaException("Computed node must declare path '{$path}'.");
				}
				$this->addComputed($node);
			}
		}
		SchemaFields::assemblePrimaryKeyFields($this, $this->collection);
		SchemaFields::assembleFlatSourcePrimaryKeys($this);
		$this->seal();
	}

	public static function forPrimaryKey(CollectionInterface $collection): self
	{
		$schema = new self($collection);
		foreach ($collection->getPrimaryKey() as $fieldName) {
			$schema->addField(new RepresentationFieldSchema($fieldName, $collection, $fieldName));
		}

		return $schema;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getCollectionName(): string
	{
		return $this->collection->getName();
	}

	/** @internal Record that this schema came from a read-only projection. */
	public function markReadOnly(): void
	{
		$this->assertMutable();
		$this->readOnly = true;
	}

	public function assertWritable(): void
	{
		$pending = [$this];
		$visited = [];
		while ($pending !== []) {
			$schema = array_pop($pending);
			if ($schema->readOnly) {
				throw new InvalidSchemaException('Read-only representation schemas cannot be used for writes.');
			}
			$id = spl_object_id($schema);
			if (isset($visited[$id])) {
				continue;
			}
			$visited[$id] = true;
			foreach ($schema->getRelations() as $relation) {
				$pending[] = $relation->getRelatedSchema();
			}
		}
	}

	public function addField(RepresentationFieldSchema $fieldSchema): void
	{
		$this->append($fieldSchema);
	}

	public function hasField(string $path): bool
	{
		return ($this->getLeaves()[$path] ?? null) instanceof RepresentationFieldSchema;
	}

	public function getField(string $path): RepresentationFieldSchema
	{
		if (! $this->hasField($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain field path '%s'.", $path));
		}

		return $this->getLeaves()[$path];
	}

	/**
	 * @return list<RepresentationFieldSchema>
	 */
	public function getFields(): array
	{
		return array_values(array_filter($this->getLeaves(), static fn (RepresentationNode $node): bool => $node instanceof RepresentationFieldSchema));
	}

	/**
	 * Fields matching a predicate, in insertion order.
	 *
	 * @param callable(RepresentationFieldSchema): bool $predicate
	 * @return list<RepresentationFieldSchema>
	 */
	public function filterFields(callable $predicate): array
	{
		$fields = [];

		foreach ($this->getFields() as $field) {
			if (! $predicate($field)) {
				continue;
			}

			$fields[] = $field;
		}

		return $fields;
	}

	/**
	 * @return list<RepresentationFieldSchema>
	 */
	public function getFieldsByRole(RepresentationFieldRole $role): array
	{
		return $this->filterFields(
			static fn (RepresentationFieldSchema $field): bool => $field->getRole() === $role,
		);
	}

	/**
	 * @return list<RepresentationFieldSchema>
	 */
	public function getPublicFields(): array
	{
		return $this->getFieldsByRole(RepresentationFieldRole::Public);
	}

	/**
	 * @return list<RepresentationFieldSchema>
	 */
	public function getImplicitFields(): array
	{
		return $this->getFieldsByRole(RepresentationFieldRole::Implicit);
	}

	/**
	 * Ordered field paths with this role (expressions and relations omitted).
	 *
	 * @return list<string>
	 */
	public function getFieldPathsByRole(RepresentationFieldRole $role): array
	{
		return $this->fieldPaths($this->getFieldsByRole($role));
	}

	/**
	 * Ordered public scalar paths at this level (Public fields + expressions).
	 * Excludes Implicit paths and relation containers.
	 *
	 * @return list<string>
	 */
	public function getPublicScalarPaths(): array
	{
		$paths = [];
		foreach ($this->nodes as $node) {
			if ($node instanceof RepresentationRelationSchema || ($node instanceof RepresentationFieldSchema && $node->isImplicit())) {
				continue;
			}
			$paths[] = $node->getPath();
		}

		return $paths;
	}

	/**
	 * Ordered Implicit scalar paths at this level (identity backfill, not public paths).
	 *
	 * @return list<string>
	 */
	public function getImplicitScalarPaths(): array
	{
		return $this->getFieldPathsByRole(RepresentationFieldRole::Implicit);
	}

	/**
	 * @return list<RepresentationFieldSchema>
	 */
	public function getWritableFieldSchemas(): array
	{
		return $this->filterFields(
			static fn (RepresentationFieldSchema $fieldSchema): bool => $fieldSchema->isWritable(),
		);
	}

	/**
	 * @param list<string> $sourcePath
	 */
	public function getFieldForSource(array $sourcePath, string $fieldName): ?RepresentationFieldSchema
	{
		$sourceKey = RepresentationFieldSchema::sourcePathKey($sourcePath);

		foreach ($this->getSources() as $source) {
			if ($source->getPathKey() === $sourceKey) {
				return $source->getBinding($fieldName);
			}
		}

		return null;
	}

	/**
	 * @param list<string> $sourcePath
	 */
	public function hasFieldForSource(array $sourcePath, string $fieldName): bool
	{
		return $this->getFieldForSource($sourcePath, $fieldName) instanceof RepresentationFieldSchema;
	}

	public function addRelation(RepresentationRelationSchema $relationSchema): void
	{
		$this->append($relationSchema);
	}

	public function hasRelation(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof RepresentationRelationSchema;
	}

	public function getRelation(string $path): RepresentationRelationSchema
	{
		if (! $this->hasRelation($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain relation path '%s'.", $path));
		}

		return $this->nodes[$path];
	}

	/**
	 * @return list<RepresentationRelationSchema>
	 */
	public function getRelations(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof RepresentationRelationSchema));
	}

	public function addExpression(RepresentationExpressionSchema $expressionSchema): void
	{
		$this->append($expressionSchema);
	}

	public function hasExpression(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof RepresentationExpressionSchema;
	}

	public function getExpression(string $path): RepresentationExpressionSchema
	{
		if (! $this->hasExpression($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain expression path '%s'.", $path));
		}

		return $this->nodes[$path];
	}

	/**
	 * @return list<RepresentationExpressionSchema>
	 */
	public function getExpressions(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof RepresentationExpressionSchema));
	}

	/**
	 * Field groupings by source path (flat / multi-record provenance).
	 * Memoized until fields or relations change; expressions are not included.
	 *
	 * @return list<RepresentationSource>
	 */
	public function getSources(): array
	{
		return $this->sourcesCache ??= RepresentationSource::fromRepresentationSchema($this);
	}

	/**
	 * Walk nested related schemas by relation-name segments from this root.
	 *
	 * @param list<string> $path
	 */
	public function findRelatedSchemaAt(array $path): ?self
	{
		$current = $this;

		foreach ($path as $segment) {
			if (! $current->hasRelation($segment) || ! $current->getRelation($segment)->hasFixedSchema()) {
				return null;
			}

			$current = $current->getRelation($segment)->getRelatedSchema();
		}

		return $current;
	}

	public function hasPath(string $path): bool
	{
		return isset($this->nodes[$path]) || isset($this->leaves[$path]);
	}

	/**
	 * @return list<string>
	 */
	public function getPaths(): array
	{
		$paths = [];
		foreach ($this->nodes as $node) {
			$paths[] = $node->getPath();
		}

		return $paths;
	}

	/** @return array<string, RepresentationNode> */
	public function getNodes(): array
	{
		return $this->nodes;
	}

	/** @return array<string, RepresentationNode> */
	public function getLeaves(): array
	{
		return $this->leaves ?? $this->nodes;
	}

	public function hasObjects(): bool
	{
		return $this->leaves !== null;
	}

	public function addObject(ObjectNode $object, ?RelationOrigin $origin = null): void
	{
		if (str_contains($object->getPath(), '.')) {
			throw new InvalidSchemaException('Object names cannot contain dots.');
		}
		$leaves = $this->getLeaves();
		foreach ($object->leaves() as $path => $node) {
			if ($this->hasPath($path)) {
				throw new InvalidSchemaException("Representation schema already contains path '{$path}'.");
			}
			if ($node instanceof FieldNode) {
				$leaves[$path] = $node->bind($this->collection, $origin, $path);
			} else {
				$this->validateInputs($node);
				$leaves[$path] = $node;
			}
		}
		$this->append($object);
		$this->leaves = $leaves;
	}

	public function addComputed(ComputedNode $node): void
	{
		$this->validateInputs($node);
		$this->append($node);
	}

	private function validateInputs(ComputedNode $node): void
	{
		foreach ($node->inputs() as $name) {
			if (! $this->collection->hasField($name)) {
				throw new InvalidSchemaException("Unknown input '{$name}' for '{$node->getPath()}'.");
			}
		}
	}

	/** @internal The compiler finishes children before sealing their parent. */
	public function seal(): void
	{
		$this->sealed = true;
	}

	private function assertMutable(): void
	{
		if ($this->sealed) {
			throw new InvalidSchemaException('Compiled representation schemas are immutable.');
		}
	}

	private function append(RepresentationNode $node): void
	{
		$this->assertMutable();
		$path = $node->getPath();
		if ($path === '') {
			throw new InvalidSchemaException('A representation node needs a non-empty path.');
		}
		if ($this->hasPath($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $path));
		}
		$this->nodes[$path] = $node;
		if ($this->leaves !== null && ! $node instanceof ObjectNode) {
			$this->leaves[$path] = $node;
		}
		$this->sourcesCache = null;
	}

	/**
	 * @param list<RepresentationFieldSchema> $fields
	 * @return list<string>
	 */
	private function fieldPaths(array $fields): array
	{
		$paths = [];
		foreach ($fields as $field) {
			$paths[] = $field->getPath();
		}

		return $paths;
	}
}
