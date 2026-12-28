<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\ResolvedMember;
use function ON\Data\Record\fieldValuesEqual;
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
final class RepresentationSchema implements RepresentationNodeInterface
{
	private const OPEN = 0;
	private const SEALED = 1;
	private const RESOLVED = 2;

	/** @var array<string, RepresentationNodeInterface|array<string, mixed>> Top-level nodes and open presentation groups. */
	private array $nodes = [];
	private int $state = self::OPEN;
	/** @var array<string, RepresentationNodeInterface>|null */
	private ?array $bindings = null;
	/** @var array<string, non-empty-list<string>>|null */
	private ?array $groupedPaths = null;
	/** @var list<array{string, ?non-empty-list<string>, bool}>|null Ordered public value placements: [path, groupedSegments, isObject]. */
	private ?array $publicPlacements = null;
	/** @var list<ComputedNode>|null */
	private ?array $computedNodes = null;
	/** @var list<RepresentationSource>|null */
	private ?array $sourcesCache = null;

	/** @var array<string, array{int|string, string}>|null */
	private ?array $fieldBindings = null;

	/** @return array<string, array{int|string, string}> Public path to structural source and logical field. */
	public function fieldBindings(): array
	{
		if ($this->fieldBindings === null) {
			$this->fieldBindings = [];
			foreach ($this->getBindings() as $path => $node) {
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

	/** @param array<array-key, string|FieldInterface|SelectionInterface|array<array-key, mixed>>|null $children */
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
		$context = new SelectionContext($this->collection, $this->origin);
		foreach ($children as $key => $selection) {
			$as = is_string($key) ? $key : null;
			if (is_string($selection) || $selection instanceof FieldInterface) {
				$this->insert($context->field($selection, $as));

				continue;
			}
			if (is_array($selection) && $as !== null) {
				$selection = new RelationSelection($as, $selection);
				$as = null;
			}
			if (! $selection instanceof SelectionInterface) {
				throw new InvalidSchemaException("Expected a logical field, relation or selection at '{$key}'.");
			}
			$this->addSelection($selection, $as);
		}
		$this->finishProjection();
	}

	/** Resolve a selection request in this schema's context and attach its validated nodes. */
	public function addSelection(SelectionInterface $selection, ?string $path = null): void
	{
		$this->assertMutable();
		$context = new SelectionContext($this->collection, $this->origin, as: $path);
		foreach ($context->compileSelection($selection) as $node) {
			$this->insert($node);
		}
	}

	public static function forPrimaryKey(CollectionInterface $collection): self
	{
		$schema = new self($collection);
		foreach ($collection->getPrimaryKey() as $fieldName) {
			$schema->insert(new FieldNode($fieldName, $collection, $fieldName));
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
		$this->index();
		$copy = new self($this->collection, origin: $this->origin);
		$copy->nodes = array_filter(
			$this->nodes,
			static fn (RepresentationNodeInterface|array $node): bool => $node instanceof ValueNodeInterface && ! ($node instanceof FieldNode && $node->isImplicit()),
		);
		$copy->readOnly = $this->readOnly;

		return $copy;
	}

	/** @internal Extend one tracked projection without changing the shared schema or rebuilding its tree. */
	public function withAdditionalFields(FieldNode ...$fields): self
	{
		return $this->withAdditionalNodes(array_map(static fn (FieldNode $field): array => [$field, null], $fields));
	}

	/**
	 * @internal Extend one tracked projection with flat or grouped value nodes without mutating the shared schema.
	 * @param list<array{0: ValueNodeInterface, 1: non-empty-list<string>|null}> $nodes
	 */
	public function withAdditionalNodes(array $nodes): self
	{
		if ($nodes === []) {
			return $this;
		}
		$extended = clone $this;
		$extended->state = self::OPEN;
		foreach ($nodes as [$node, $segments]) {
			if ($segments === null && $node instanceof FieldNode && ! $node->isImplicit()
				&& ($extended->nodes[$node->getPath()] ?? null) instanceof FieldNode
				&& $extended->nodes[$node->getPath()]->isImplicit()) {
				unset($extended->nodes[$node->getPath()]);
				$extended->invalidateIndex();
			}
			$extended->insert($node, $segments);
		}
		$extended->seal();

		return $extended;
	}

	/**
	 * Insert a node at its flat path or inside nested presentation groups.
	 *
	 * @param non-empty-list<string>|null $segments Explicit path segments; null keeps the node flat.
	 */
	public function insert(RepresentationNodeInterface $node, ?array $segments = null): void
	{
		$this->assertMutable();
		if ($node instanceof self) {
			throw new InvalidSchemaException('Cannot insert a RepresentationSchema directly as a child node.');
		}
		if ($node instanceof ObjectNode) {
			$prefix = $segments ?? [$node->getPath()];
			if ($node->children === []) {
				$this->descend($prefix);
			}
			foreach ($node->children as $name => $child) {
				$this->insert($child, [...$prefix, $name]);
			}

			return;
		}

		$grouped = $segments !== null && count($segments) > 1;
		$path = $segments === null ? $node->getPath() : implode('.', $segments);
		if ($path === '' || ($grouped && ! $node instanceof ValueNodeInterface)) {
			throw new InvalidSchemaException($path === '' ? 'A representation node needs a non-empty path.' : "Node '{$path}' cannot be nested inside a presentation group.");
		}
		if ($segments !== null && $node->getPath() !== $path) {
			throw new InvalidSchemaException("Node path '{$node->getPath()}' does not match insertion path '{$path}'.");
		}
		$leaf = $segments === null ? $path : $segments[array_key_last($segments)];
		if ($segments !== null && ($leaf === '' || str_contains($leaf, '.'))) {
			throw new InvalidSchemaException("Invalid presentation segment '{$leaf}'.");
		}

		$parent = &$this->nodes;
		if ($grouped) {
			if (array_key_exists($path, $this->nodes)) {
				throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $path));
			}
			$parent = &$this->descend(array_slice($segments, 0, -1));
		} elseif (str_contains($path, '.') && $this->hasPath($path)) {
			throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $path));
		}
		if (array_key_exists($leaf, $parent)) {
			throw new InvalidSchemaException(
				is_array($parent[$leaf]) || $parent[$leaf] instanceof ObjectNode
					? "Conflicting dotted-key path '{$path}'."
					: sprintf("Representation schema already contains path '%s'.", $path),
			);
		}

		$parent[$leaf] = $node;
		$this->invalidateIndex();
	}

	/** @internal Match a wildcard against a top-level field without indexing an unfinished projection. */
	public function findDirectField(string $path): ?FieldNode
	{
		$node = $this->nodes[$path] ?? null;

		return $node instanceof FieldNode ? $node : null;
	}

	public function hasField(string $path): bool
	{
		return ($this->getBindings()[$path] ?? null) instanceof FieldNode;
	}

	public function getField(string $path): FieldNode
	{
		$node = $this->getBindings()[$path] ?? null;
		if (! $node instanceof FieldNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain field path '%s'.", $path));
		}

		return $node;
	}

	/**
	 * @return list<FieldNode>
	 */
	public function getFields(): array
	{
		return array_values(array_filter($this->getBindings(), static fn (RepresentationNodeInterface $node): bool => $node instanceof FieldNode));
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
			if (! $node instanceof ValueNodeInterface) {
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

	public function hasRelation(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof RelationNode;
	}

	public function getRelation(string $path): RelationNode
	{
		$node = $this->nodes[$path] ?? null;
		if (! $node instanceof RelationNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain relation path '%s'.", $path));
		}

		return $node;
	}

	/**
	 * @return list<RelationNode>
	 */
	public function getRelations(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNodeInterface|array $node): bool => $node instanceof RelationNode));
	}

	public function hasDeferredRelation(string $path): bool
	{
		return ($this->nodes[$path] ?? null) instanceof DeferredRelationNode;
	}

	public function getDeferredRelation(string $path): DeferredRelationNode
	{
		$node = $this->nodes[$path] ?? null;
		if (! $node instanceof DeferredRelationNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain deferred relation path '%s'.", $path));
		}

		return $node;
	}

	/**
	 * @return list<DeferredRelationNode>
	 */
	public function getDeferredRelations(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNodeInterface|array $node): bool => $node instanceof DeferredRelationNode));
	}

	/**
	 * @internal
	 *
	 * @return list<AbstractRelationNode>
	 */
	public function getRelationNodes(): array
	{
		return array_values(array_filter($this->nodes, static fn (RepresentationNodeInterface|array $node): bool => $node instanceof AbstractRelationNode));
	}

	public function hasExpression(string $path): bool
	{
		return ($this->getBindings()[$path] ?? null) instanceof ExpressionNode;
	}

	public function getExpression(string $path): ExpressionNode
	{
		$node = $this->getBindings()[$path] ?? null;
		if (! $node instanceof ExpressionNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain expression path '%s'.", $path));
		}

		return $node;
	}

	/**
	 * @return list<ExpressionNode>
	 */
	public function getExpressions(): array
	{
		return array_values(array_filter($this->getBindings(), static fn (RepresentationNodeInterface $node): bool => $node instanceof ExpressionNode));
	}

	public function hasComputed(string $path): bool
	{
		return ($this->getBindings()[$path] ?? null) instanceof ComputedNode;
	}

	public function getComputed(string $path): ComputedNode
	{
		$node = $this->getBindings()[$path] ?? null;
		if (! $node instanceof ComputedNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain computed path '%s'.", $path));
		}

		return $node;
	}

	/** @return list<ComputedNode> */
	public function getComputedNodes(): array
	{
		$this->index();

		return $this->computedNodes ?? [];
	}

	/**
	 * Indexed public value placements in presentation order: [path, groupedSegments|null, isObject].
	 *
	 * @internal
	 * @return list<array{string, ?non-empty-list<string>, bool}>
	 */
	public function publicPlacements(): array
	{
		$this->index();

		return $this->publicPlacements ?? [];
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
		return isset($this->getBindings()[$path]);
	}

	/**
	 * @return list<string>
	 */
	public function getPaths(): array
	{
		return array_keys($this->nodes);
	}

	/** @return array<string, RepresentationNodeInterface> Selected children in presentation order, excluding implicit keys. */
	public function getNodes(): array
	{
		$this->index();

		/** @var array<string, RepresentationNodeInterface> $nodes */
		$nodes = $this->nodes;

		return array_filter($nodes, static fn (RepresentationNodeInterface $node): bool => ! $node instanceof FieldNode || $node->isPublic());
	}

	/** @return array<string, RepresentationNodeInterface> All bindings, including implicit keys and grouped children. */
	public function getBindings(): array
	{
		$this->index();

		return $this->bindings ?? [];
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedPaths(): array
	{
		$this->index();

		return $this->groupedPaths ?? [];
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedFieldPaths(): array
	{
		return array_filter($this->getGroupedPaths(), $this->hasField(...), ARRAY_FILTER_USE_KEY);
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedValuePaths(): array
	{
		return array_filter(
			$this->getGroupedPaths(),
			fn (string $path): bool => $this->hasField($path) || $this->hasComputed($path),
			ARRAY_FILTER_USE_KEY,
		);
	}

	/** @return array<string, mixed> */
	public function rootValues(array $properties): array
	{
		$values = $this->getSource($this->representedPath)?->writeValues($properties) ?? [];
		foreach ($this->getComputedNodes() as $computed) {
			if (! $computed->isWritable()) {
				continue;
			}
			$path = $computed->getPath();
			if (! array_key_exists($path, $properties)) {
				continue;
			}
			$assignments = $computed->decompose($properties[$path]);
			foreach ($assignments as $outputKey => $value) {
				$outputField = $computed->getOutputs()[$outputKey];
				if ($outputField->getSourcePath() !== $this->representedPath) {
					continue;
				}
				if (! $outputField->isWritable()) {
					throw new InvalidArgumentException("Computed '{$path}' cannot write read-only field '{$outputField->getCollectionName()}.{$outputField->getFieldName()}'.");
				}
				$fieldName = $outputField->getFieldName();
				if (array_key_exists($fieldName, $values) && ! fieldValuesEqual($values[$fieldName], $value)) {
					throw new InvalidArgumentException("Projection aliases disagree on field '{$fieldName}' of '{$outputField->getCollectionName()}'.");
				}
				$values[$fieldName] = $value;
			}
		}

		return $values;
	}

	/**
	 * @param non-empty-list<string> $segments
	 * @return array<string, mixed>
	 */
	private function &descend(array $segments): array
	{
		$prefix = '';
		foreach ($segments as $i => $segment) {
			if ($segment === '' || str_contains($segment, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
			}
			$prefix = $i === 0 ? $segment : $prefix . '.' . $segment;
			if ($i > 0 && isset($this->nodes[$prefix])) {
				throw new InvalidSchemaException("Representation schema already contains path '{$prefix}'.");
			}
		}

		// Opening a group changes the tree even if a later child is rejected.
		$this->invalidateIndex();
		$cursor = &$this->nodes;
		foreach ($segments as $i => $segment) {
			if (! array_key_exists($segment, $cursor)) {
				if ($i === 0) {
					$member = ($this->origin ?? $this->collection)->resolveMember($segment);
					if ($member instanceof ResolvedMember && $member->member instanceof RelationInterface) {
						throw new InvalidSchemaException("Presentation group '{$segment}' conflicts with relation '{$segment}'.");
					}
				}
				$cursor[$segment] = [];
			} elseif ($cursor[$segment] instanceof ObjectNode) {
				$cursor[$segment] = $cursor[$segment]->children;
			} elseif (! is_array($cursor[$segment])) {
				$prefix = implode('.', array_slice($segments, 0, $i + 1));

				throw new InvalidSchemaException("Conflicting dotted-key path '{$prefix}'.");
			}
			$cursor = &$cursor[$segment];
		}

		return $cursor;
	}

	private function invalidateIndex(): void
	{
		$this->bindings = $this->groupedPaths = $this->publicPlacements = $this->computedNodes = $this->sourcesCache = $this->fieldBindings = null;
	}

	private function index(): void
	{
		if ($this->bindings !== null) {
			return;
		}
		$bindings = $grouped = $placements = $computed = [];
		$this->nodes = $this->materialize($this->nodes, [], $bindings, $grouped, $placements, $computed);
		$this->bindings = $bindings;
		$this->groupedPaths = $grouped;
		$this->publicPlacements = $placements;
		$this->computedNodes = $computed;
	}

	/**
	 * @param array<string, RepresentationNodeInterface|array<string, mixed>> $entries
	 * @param list<string> $prefix
	 * @param array<string, RepresentationNodeInterface> $bindings
	 * @param array<string, non-empty-list<string>> $grouped
	 * @param list<array{string, ?non-empty-list<string>, bool}> $placements
	 * @param list<ComputedNode> $computed
	 * @return array<string, RepresentationNodeInterface>
	 */
	private function materialize(array $entries, array $prefix, array &$bindings, array &$grouped, array &$placements, array &$computed): array
	{
		$nodes = [];
		foreach ($entries as $name => $entry) {
			$segments = [...$prefix, $name];
			$path = $prefix === [] ? $name : implode('.', $segments);
			$groupedSegments = $prefix !== [] ? $segments : null;
			if ($groupedSegments !== null) {
				$grouped[$path] = $groupedSegments;
			}
			if (is_array($entry)) {
				$bindings[$path] = null;
				$placements[] = [$path, $groupedSegments, true];
				/** @var array<string, ValueNodeInterface> $children */
				$children = $this->materialize($entry, $segments, $bindings, $grouped, $placements, $computed);
				$entry = new ObjectNode($path, $children);
			} elseif ($entry instanceof ObjectNode) {
				$bindings[$path] = $entry;
				$placements[] = [$path, $groupedSegments, true];
				foreach ($entry->descendants() as $childPath => $child) {
					$childSegments = explode('.', $childPath);
					$bindings[$childPath] = $child;
					$grouped[$childPath] = $childSegments;
					if ($child instanceof ComputedNode) {
						$computed[] = $child;
					}
					if ($child->isPublic()) {
						$placements[] = [$childPath, $childSegments, $child instanceof ObjectNode];
					}
				}
			} elseif ($entry instanceof ValueNodeInterface) {
				if ($entry instanceof ComputedNode) {
					$computed[] = $entry;
				}
				if ($entry->isPublic()) {
					$placements[] = [$path, $groupedSegments, false];
				}
			}
			assert($entry instanceof RepresentationNodeInterface);
			$nodes[$name] = $bindings[$path] = $entry;
		}

		return $nodes;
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
