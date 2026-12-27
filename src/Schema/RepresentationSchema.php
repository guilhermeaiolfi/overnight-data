<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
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
final class RepresentationSchema implements RepresentationNode
{
	private const OPEN = 0;
	private const SEALED = 1;
	private const RESOLVED = 2;

	/** @var array<string, RepresentationNode> */
	private array $nodes = [];
	/** @var array<string, non-empty-list<string>> Only explicit object children have nested output paths. */
	private array $groupedPaths = [];
	private int $state = self::OPEN;
	/** @var list<RepresentationSource>|null */
	private ?array $sourcesCache = null;

	/** @var array<string, array{int|string, string}>|null */
	private ?array $fieldBindings = null;

	/** @return array<string, array{int|string, string}> Public path to structural source and logical field. */
	public function fieldBindings(): array
	{
		if ($this->fieldBindings === null) {
			$this->fieldBindings = [];
			foreach ($this->nodes as $path => $node) {
				if ($node instanceof FieldNode && $node->isPublic()) {
					$this->fieldBindings[$path] = [$node->getSourcePathKey(), $node->getFieldName()];
				}
			}
		}

		return $this->fieldBindings;
	}
	private bool $readOnly = false;
	/** @var list<string> */
	private readonly array $representedPath;
	private readonly string $representedKey;

	/** @param array<array-key, string|FieldInterface|ObjectSelection|RelationSelection|ComputedNode|array>|null $children */
	public function __construct(
		private readonly CollectionInterface $collection,
		?array $children = null,
		private readonly ?RelationInterface $origin = null,
	) {
		$collection->assertBuilt('RepresentationSchema');
		$this->representedPath = RelationPath::names($origin?->getRelationPath()->resultLinks() ?? []);
		$this->representedKey = FieldNode::sourcePathKey($this->representedPath);
		if ($children !== null) {
			$this->bindChildren($children);
		}
	}

	public function getPath(): string
	{
		return '';
	}

	public function getOrigin(): ?RelationInterface
	{
		return $this->origin;
	}

	/** @return list<string> Path from the iterated record to the record represented by this object. */
	public function getRepresentedPath(): array
	{
		return $this->representedPath;
	}

	public function getRepresentedSourceKey(): string
	{
		return $this->representedKey;
	}

	private function bindChildren(array $children): void
	{
		$relation = $this->origin;
		foreach ($children as $key => $selection) {
			if (is_string($selection) || $selection instanceof FieldInterface) {
				$path = is_string($key) ? $key : (is_string($selection) ? $selection : $selection->getName());
				$this->addField(SchemaFields::bindField($this->collection, $relation, $selection, $path));

				continue;
			} elseif (is_array($selection) && is_string($key)) {
				$selection = new RelationSelection($key, $selection);
			}
			if (! $selection instanceof ProjectionSelection) {
				throw new InvalidSchemaException("Expected a logical field, relation or selection at '{$key}'.");
			}
			$this->addSelection($selection, is_string($key) ? $key : null);
		}
		$this->finishProjection();
	}

	/** Resolve a request in the same context for fluent queries and reusable schemas. */
	public function addSelection(ProjectionSelection $selection, ?string $path = null): void
	{
		$this->assertMutable();
		$path ??= $selection->getPath();
		if ($selection instanceof ObjectSelection) {
			$this->addObject($selection->bind($this->collection, $this->origin, $path));
		} elseif ($selection instanceof RelationSelection) {
			$this->bindRelation($path, $selection);
		} elseif ($selection instanceof ComputedNode && $selection->getPath() === $path) {
			$this->addComputed($selection);
		} else {
			throw new InvalidSchemaException("Invalid selection at '{$path}'.");
		}
	}

	private function bindRelation(string $path, RelationSelection $selection): void
	{
		$relation = $selection->resolve($this->collection, $this->origin);
		$origin = $relation->getRelationPath();
		if ($origin->destination !== null) {
			$this->addRelation(new RelationNode(
				$path,
				$this->collection,
				$relation->getName(),
				new self($origin->destination, $selection->children, $relation),
				origin: $this->origin,
			));

			return;
		}

		$this->addRelation(new DeferredRelationNode(
			$path,
			$this->collection,
			$relation->getName(),
			$selection->children,
			origin: $this->origin,
		));
	}

	public static function forPrimaryKey(CollectionInterface $collection): self
	{
		$schema = new self($collection);
		foreach ($collection->getPrimaryKey() as $fieldName) {
			$schema->addField(new FieldNode($fieldName, $collection, $fieldName));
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
		$duplicate = null;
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
			if ($schema->getDeferredRelations() !== []) {
				throw new InvalidSchemaException('Read-only representation schemas cannot be used for writes.');
			}
			$relations = [];
			foreach ($schema->getRelations() as $relation) {
				if (! $relation->isVisible()) {
					throw new InvalidSchemaException('Read-only representation schemas cannot be used for writes.');
				}
				$definitionId = spl_object_id($relation->getDefinition());
				if (isset($relations[$definitionId])) {
					$duplicate ??= $relation->getRelationName();
				}
				$relations[$definitionId] = true;
				$pending[] = $relation->getRelatedSchema();
			}
		}

		if ($duplicate !== null) {
			throw new InvalidSchemaException(sprintf(
				"Writable representation schema cannot map relation '%s' more than once.",
				$duplicate,
			));
		}
	}

	/** @internal Start a level with the same scalar bindings. New relations may change implicit key paths. */
	public function copyScalarSelections(): self
	{
		$copy = new self($this->collection, origin: $this->origin);
		$copy->nodes = array_filter(
			$this->nodes,
			static fn (RepresentationNode $node): bool => ! $node instanceof AbstractRelationNode && ! ($node instanceof FieldNode && $node->isImplicit()),
		);
		$copy->groupedPaths = $this->groupedPaths;
		$copy->readOnly = $this->readOnly;

		return $copy;
	}

	/** @internal Extend one tracked projection without changing the shared schema or rebuilding its tree. */
	public function withAdditionalFields(FieldNode ...$fields): self
	{
		if ($fields === []) {
			return $this;
		}
		$extended = clone $this;
		$extended->state = self::OPEN;
		foreach ($fields as $field) {
			$extended->addField($field);
		}
		$extended->seal();

		return $extended;
	}

	public function addField(FieldNode $fieldSchema): void
	{
		$this->append($fieldSchema);
	}

	public function hasField(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof FieldNode;
	}

	public function getField(string $path): FieldNode
	{
		if (! $this->hasField($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain field path '%s'.", $path));
		}

		return $this->nodes[$path];
	}

	/**
	 * @return list<FieldNode>
	 */
	public function getFields(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof FieldNode));
	}

	/**
	 * Fields matching a predicate, in insertion order.
	 *
	 * @param callable(FieldNode): bool $predicate
	 * @return list<FieldNode>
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
	 * @return list<FieldNode>
	 */
	public function getFieldsByRole(RepresentationFieldRole $role): array
	{
		return $this->filterFields(
			static fn (FieldNode $field): bool => $field->getRole() === $role,
		);
	}

	/**
	 * @return list<FieldNode>
	 */
	public function getPublicFields(): array
	{
		return $this->getFieldsByRole(RepresentationFieldRole::Public);
	}

	/**
	 * @return list<FieldNode>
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
		foreach ($this->getNodes() as $node) {
			if ($node instanceof AbstractRelationNode) {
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
	 * @return list<FieldNode>
	 */
	public function getWritableFieldSchemas(): array
	{
		return $this->filterFields(
			static fn (FieldNode $fieldSchema): bool => $fieldSchema->isWritable(),
		);
	}

	/**
	 * @param list<string> $sourcePath
	 */
	public function getFieldForSource(array $sourcePath, string $fieldName): ?FieldNode
	{
		return $this->getSource($sourcePath)?->getBinding($fieldName);
	}

	/** @param list<string> $sourcePath */
	public function getSource(array $sourcePath): ?RepresentationSource
	{
		foreach ($this->getSources() as $source) {
			if ($source->getPath() === $sourcePath) {
				return $source;
			}
		}

		return null;
	}

	/**
	 * @param list<string> $sourcePath
	 */
	public function hasFieldForSource(array $sourcePath, string $fieldName): bool
	{
		return $this->getFieldForSource($sourcePath, $fieldName) instanceof FieldNode;
	}

	public function addRelation(AbstractRelationNode $relationSchema): void
	{
		$this->append($relationSchema);
	}

	public function hasRelation(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof RelationNode;
	}

	public function getRelation(string $path): RelationNode
	{
		if (! $this->hasRelation($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain relation path '%s'.", $path));
		}

		return $this->nodes[$path];
	}

	/**
	 * @return list<RelationNode>
	 */
	public function getRelations(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof RelationNode));
	}

	public function hasDeferredRelation(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof DeferredRelationNode;
	}

	public function getDeferredRelation(string $path): DeferredRelationNode
	{
		if (! $this->hasDeferredRelation($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain deferred relation path '%s'.", $path));
		}

		return $this->nodes[$path];
	}

	/**
	 * @return list<DeferredRelationNode>
	 */
	public function getDeferredRelations(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof DeferredRelationNode));
	}

	/**
	 * @internal
	 *
	 * @return list<AbstractRelationNode>
	 */
	public function getRelationNodes(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof AbstractRelationNode));
	}

	public function addExpression(ExpressionNode $expressionSchema): void
	{
		$this->append($expressionSchema);
	}

	public function hasExpression(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof ExpressionNode;
	}

	public function getExpression(string $path): ExpressionNode
	{
		if (! $this->hasExpression($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain expression path '%s'.", $path));
		}

		return $this->nodes[$path];
	}

	/**
	 * @return list<ExpressionNode>
	 */
	public function getExpressions(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNode $node): bool => $node instanceof ExpressionNode));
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
			if (! $current->hasRelation($segment)) {
				return null;
			}

			$current = $current->getRelation($segment)->getRelatedSchema();
		}

		return $current;
	}

	public function hasPath(string $path): bool
	{
		return isset($this->nodes[$path]);
	}

	/**
	 * @return list<string>
	 */
	public function getPaths(): array
	{
		return array_keys($this->directBindings());
	}

	/** @return array<string, RepresentationNode> Selected children in presentation order, excluding implicit keys. */
	public function getNodes(): array
	{
		return array_filter($this->directBindings(), static fn (RepresentationNode $node): bool => ! $node instanceof FieldNode || $node->isPublic());
	}

	/** @return array<string, RepresentationNode> */
	private function directBindings(): array
	{
		return $this->groupedPaths === [] ? $this->nodes : array_diff_key($this->nodes, $this->groupedPaths);
	}

	/** @return array<string, RepresentationNode> All bindings, including implicit keys and grouped children. */
	public function getBindings(): array
	{
		return $this->nodes;
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedPaths(): array
	{
		return $this->groupedPaths;
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedFieldPaths(): array
	{
		return array_filter($this->groupedPaths, $this->hasField(...), ARRAY_FILTER_USE_KEY);
	}

	/** @return array<string, mixed> */
	public function rootValues(array $properties): array
	{
		return $this->getSource($this->representedPath)?->writeValues($properties) ?? [];
	}

	/**
	 * @internal Attach explicit output aliases to the same objects as declared selections.
	 * @param array<string, non-empty-list<string>> $aliases
	 */
	public function groupAliases(array $aliases): void
	{
		if ($aliases === []) {
			return;
		}
		$this->assertMutable();
		$roots = [];
		foreach ($aliases as $path => $segments) {
			$child = $this->nodes[$path] ?? null;
			if (! $child instanceof FieldNode && ! $child instanceof ExpressionNode) {
				continue;
			}
			$roots[$path] = $segments[0];
			while (count($segments) > 1) {
				$name = array_pop($segments);
				$prefix = implode('.', $segments);
				$parent = $this->nodes[$prefix] ?? null;
				if ($parent !== null && ! $parent instanceof ObjectNode) {
					throw new InvalidSchemaException("Conflicting dotted-key path '{$prefix}'.");
				}
				$children = $parent->children ?? [];
				$children[$name] = $child;
				$child = $this->nodes[$prefix] = new ObjectNode($parent->selection ?? $prefix, $children);
			}
		}

		// Index each object once at its first selection, before its descendants.
		$bindings = $this->nodes;
		$this->nodes = [];
		foreach ($bindings as $path => $node) {
			$root = $roots[$path] ?? $path;
			if (isset($this->nodes[$root])) {
				continue;
			}
			$node = $bindings[$root];
			if ($node instanceof ObjectNode) {
				$this->addObject($node);
			} else {
				$this->nodes[$root] = $node;
			}
		}
	}

	private function addObject(ObjectNode $object): void
	{
		if (str_contains($object->getPath(), '.')) {
			throw new InvalidSchemaException('Object names cannot contain dots.');
		}
		$bindings = [];
		foreach ($object->descendants() as $path => $node) {
			if ($this->hasPath($path)) {
				throw new InvalidSchemaException("Representation schema already contains path '{$path}'.");
			}
			if ($node instanceof ComputedNode) {
				$this->validateInputs($node);
			}
			$bindings[$path] = $node;
		}
		$this->append($object);
		foreach ($bindings as $path => $binding) {
			$this->nodes[$path] = $binding;
			$this->groupedPaths[$path] = explode('.', $path);
		}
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

	/** @internal A frozen, manually assembled schema can still have custom field rules. */
	public function seal(): void
	{
		if ($this->state === self::OPEN) {
			$this->state = self::SEALED;
		}
	}

	/** @internal Only the selection resolvers complete a projection, after resolving its children. */
	public function finishProjection(): void
	{
		$this->assertMutable();
		SchemaFields::assembleIdentities($this);
		$this->state = self::RESOLVED;
	}

	/** @internal */
	public function isResolved(): bool
	{
		return $this->state === self::RESOLVED;
	}

	private function assertMutable(): void
	{
		if ($this->state !== self::OPEN) {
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
		$this->sourcesCache = $this->fieldBindings = null;
	}

	/**
	 * @param list<FieldNode> $fields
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
