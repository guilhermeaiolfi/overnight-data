<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use function array_key_exists;
use function array_pop;
use function array_slice;
use function assert;
use Closure;
use function count;
use function explode;
use function implode;
use InvalidArgumentException;
use function is_array;
use function is_string;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Support\ValueComparison;
use function spl_object_id;
use function sprintf;
use function str_contains;
use function strstr;

/**
 * Path + persistence provenance graph for one representation shape: a root
 * collection and an ordered tree of named nodes.
 *
 * Nested relations and flat `sourcePath` fields live on the same graph.
 * Attach binds {@see getSources()} then walks {@see getRelations()}.
 *
 * Durable model compiled from queries or built manually; consumed by Session
 * sync/adoption and by Query execution. Lives outside ORM so Query can depend
 * on it without importing ORM.
 */
final class RepresentationSchema implements RepresentationNodeInterface
{
	private const OPEN = 0;
	private const LOCKED = 1;
	private const RESOLVED = 2;

	/** @var array<string, RepresentationNodeInterface> */
	private array $nodes = [];
	private int $state = self::OPEN;
	/** @var array<string, RepresentationNodeInterface>|null */
	private ?array $publicNodesCache = null;
	/** @var array<string, RepresentationNodeInterface>|null */
	private ?array $flatAllNodesCache = null;
	/** @var array<string, FieldNode>|null */
	private ?array $publicFieldsCache = null;
	/** @var array<string, non-empty-list<string>>|null */
	private ?array $groupedPathsCache = null;
	/** @var list<ComputedNode>|null */
	private ?array $computedNodesCache = null;
	/** @var list<ExpressionNode>|null */
	private ?array $expressionsCache = null;
	/** @var list<RepresentationSource>|null */
	private ?array $sourcesCache = null;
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
		$nodes = [];
		foreach ($children as $key => $selection) {
			$as = is_string($key) ? $key : null;
			if (is_string($selection) || $selection instanceof FieldInterface) {
				$nodes[] = $context->field($selection, $as);

				continue;
			}
			if (is_array($selection) && $as !== null) {
				$selection = new RelationSelection($as, $selection);
				$as = null;
			}
			if (! $selection instanceof SelectionInterface) {
				throw new InvalidSchemaException("Expected a logical field, relation or selection at '{$key}'.");
			}
			$itemContext = $as === null ? $context : new SelectionContext($this->collection, $this->origin, as: $as);
			foreach ($itemContext->compileSelection($selection) as $node) {
				$nodes[] = $node;
			}
		}
		if ($nodes !== []) {
			$this->insertAll($nodes);
		}
		$this->finishProjection();
	}

	/** Resolve a selection request in this schema's context and attach its validated nodes atomically. */
	public function addSelection(SelectionInterface $selection, ?string $path = null): void
	{
		$this->assertMutable();
		$context = new SelectionContext($this->collection, $this->origin, as: $path);
		$this->insertAll($context->compileSelection($selection));
	}

	public static function forPrimaryKey(CollectionInterface $collection): self
	{
		$schema = new self($collection);
		$fields = [];
		foreach ($collection->getPrimaryKey() as $fieldName) {
			$fields[] = new FieldNode($fieldName, $collection, $fieldName);
		}
		if ($fields !== []) {
			$schema->insertAll($fields);
		}

		return $schema;
	}

	public static function forDefaults(CollectionInterface $collection, ?RelationInterface $origin = null): self
	{
		$schema = new self($collection, origin: $origin);
		$fields = FieldNode::defaults($collection, $origin);
		if ($fields !== []) {
			$schema->insertAll($fields);
		}
		$schema->insertIdentityFields();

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
			$relations = [];
			foreach ($schema->getRelationNodes() as $node) {
				if ($node instanceof DeferredRelationNode) {
					throw new InvalidSchemaException('Read-only representation schemas cannot be used for writes.');
				}
				if (! $node instanceof RelationNode) {
					continue;
				}
				if (! $node->isVisible()) {
					throw new InvalidSchemaException('Read-only representation schemas cannot be used for writes.');
				}
				$definitionId = spl_object_id($node->getDefinition());
				if (isset($relations[$definitionId])) {
					$duplicate ??= $node->getRelationName();
				}
				$relations[$definitionId] = true;
				$pending[] = $node->getRelatedSchema();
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
		$copy->readOnly = $this->readOnly;
		$nodes = [];
		foreach ($this->getNodes() as $node) {
			if ($node instanceof ValueNodeInterface) {
				$nodes[] = $node;
			}
		}
		if ($nodes !== []) {
			$copy->insertAll($nodes);
		}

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
		$extended->insertAll($fields);
		$extended->lock();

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
		$this->commitInsertions([[$node, $segments]]);
	}

	/**
	 * Insert multiple nodes atomically. If any node conflicts, the schema stays unchanged.
	 *
	 * @internal
	 * @param list<RepresentationNodeInterface> $nodes
	 */
	public function insertAll(array $nodes): void
	{
		$this->assertMutable();
		$entries = [];
		foreach ($nodes as $node) {
			$entries[] = [$node, null];
		}
		$this->commitInsertions($entries);
	}

	/** Return a node by path, walking ObjectNode children directly when the flat cache is cold. */
	public function find(string $path): ?RepresentationNodeInterface
	{
		if ($this->flatAllNodesCache !== null) {
			return $this->flatAllNodesCache[$path] ?? null;
		}
		if (array_key_exists($path, $this->nodes)) {
			return $this->nodes[$path];
		}

		return self::findInMap($this->nodes, $path);
	}

	public function get(string $path): RepresentationNodeInterface
	{
		return $this->find($path) ?? throw new InvalidSchemaException(sprintf("Representation schema does not contain path '%s'.", $path));
	}

	public function hasPath(string $path): bool
	{
		return $this->find($path) !== null;
	}

	public function hasField(string $path): bool
	{
		return $this->find($path) instanceof FieldNode;
	}

	public function getField(string $path): FieldNode
	{
		$node = $this->find($path);
		if (! $node instanceof FieldNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain field path '%s'.", $path));
		}

		return $node;
	}

	/** @return array<string, FieldNode> */
	public function getFields(?bool $public = null, ?bool $writable = null): array
	{
		if ($public === true && $writable === null && $this->publicFieldsCache !== null) {
			return $this->publicFieldsCache;
		}

		$fields = [];
		foreach ($this->getNodes(flatten: true, includeImplicit: true) as $path => $node) {
			if (! $node instanceof FieldNode) {
				continue;
			}
			if ($public !== null && $node->isPublic() !== $public) {
				continue;
			}
			if ($writable !== null && $node->isWritable() !== $writable) {
				continue;
			}
			$fields[$path] = $node;
		}

		if ($public === true && $writable === null) {
			return $this->publicFieldsCache = $fields;
		}

		return $fields;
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

	/** @return list<RelationNode> */
	public function getRelations(): array
	{
		$relations = [];
		foreach ($this->nodes as $node) {
			if ($node instanceof RelationNode) {
				$relations[] = $node;
			}
		}

		return $relations;
	}

	/**
	 * @internal
	 * @return list<AbstractRelationNode>
	 */
	public function getRelationNodes(): array
	{
		$relations = [];
		foreach ($this->nodes as $node) {
			if ($node instanceof AbstractRelationNode) {
				$relations[] = $node;
			}
		}

		return $relations;
	}

	/** @return list<ExpressionNode> */
	public function getExpressions(): array
	{
		if ($this->expressionsCache !== null) {
			return $this->expressionsCache;
		}

		$expressions = [];
		foreach ($this->getNodes(flatten: true, includeImplicit: true) as $node) {
			if ($node instanceof ExpressionNode) {
				$expressions[] = $node;
			}
		}

		return $this->expressionsCache = $expressions;
	}

	/** @return list<ComputedNode> */
	public function getComputedNodes(): array
	{
		if ($this->computedNodesCache !== null) {
			return $this->computedNodesCache;
		}

		$computed = [];
		foreach ($this->getNodes(flatten: true, includeImplicit: true) as $node) {
			if ($node instanceof ComputedNode) {
				$computed[] = $node;
			}
		}

		return $this->computedNodesCache = $computed;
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

	/** @return array<string, RepresentationNodeInterface> */
	public function getNodes(bool $flatten = false, bool $includeImplicit = false): array
	{
		if (! $flatten) {
			if ($includeImplicit) {
				return $this->nodes;
			}
			if ($this->publicNodesCache !== null) {
				return $this->publicNodesCache;
			}
			$public = [];
			foreach ($this->nodes as $name => $node) {
				if (! $node instanceof FieldNode || $node->isPublic()) {
					$public[$name] = $node;
				}
			}

			return $this->publicNodesCache = $public;
		}

		if ($includeImplicit) {
			if ($this->flatAllNodesCache !== null) {
				return $this->flatAllNodesCache;
			}
			$flat = [];
			self::collectFlatNodes($this->nodes, $flat, includeImplicit: true);

			return $this->flatAllNodesCache = $flat;
		}

		$flat = [];
		self::collectFlatNodes($this->nodes, $flat, includeImplicit: false);

		return $flat;
	}

	/** @return array<string, non-empty-list<string>> Grouped leaf paths to explicit segment lists. */
	public function getGroupedPaths(): array
	{
		if ($this->groupedPathsCache !== null) {
			return $this->groupedPathsCache;
		}

		$paths = [];
		foreach ($this->nodes as $name => $node) {
			if ($node instanceof ObjectNode) {
				self::collectGroupedLeafPaths($node, [$name], $paths);
			}
		}

		return $this->groupedPathsCache = $paths;
	}

	/** @return array<string, mixed> */
	public function getRootValues(array $properties): array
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
				if (array_key_exists($fieldName, $values) && ! ValueComparison::equals($values[$fieldName], $value)) {
					throw new InvalidArgumentException("Projection aliases disagree on field '{$fieldName}' of '{$outputField->getCollectionName()}'.");
				}
				$values[$fieldName] = $value;
			}
		}

		return $values;
	}

	/** @internal A frozen, manually assembled schema and its nested relation schemas become immutable. */
	public function lock(): void
	{
		if ($this->state !== self::OPEN) {
			return;
		}
		$this->state = self::LOCKED;
		$this->lockNestedSchemas();
	}

	/** @internal Only the selection resolvers complete a projection, after resolving its children. */
	public function finishProjection(): void
	{
		$this->assertMutable();
		$this->insertIdentityFields();
		$this->state = self::RESOLVED;
		$this->lockNestedSchemas();
	}

	/** @internal */
	public function isResolved(): bool
	{
		return $this->state === self::RESOLVED;
	}

	private function lockNestedSchemas(): void
	{
		foreach ($this->nodes as $node) {
			if ($node instanceof RelationNode) {
				$node->getRelatedSchema()->lock();
			}
		}
	}

	private function insertIdentityFields(): void
	{
		$path = $this->origin?->getRelationPath();
		$represented = $this->representedPath;
		$sources = $this->getSources();
		$existing = [];
		foreach ($sources as $source) {
			$sourceKey = $source->getPathKey();
			foreach ($source->getFields() as $field) {
				$existing[$sourceKey][$field->getFieldName()] = true;
			}
		}

		$reserved = [];
		$toInsert = [];
		$queue = function (CollectionInterface $collection, array $sourcePath, array $links) use ($represented, &$existing, &$reserved, &$toInsert): void {
			if (! $collection->hasPrimaryKey()) {
				return;
			}
			$sourceKey = FieldNode::sourcePathKey($sourcePath);
			$isRepresented = $represented === $sourcePath;
			foreach ($collection->getPrimaryKey() as $fieldName) {
				if (isset($existing[$sourceKey][$fieldName])) {
					continue;
				}
				$base = $isRepresented ? $fieldName : implode('.', [...$sourcePath, $fieldName]);
				$identityPath = $base;
				$n = 2;
				while (isset($reserved[$identityPath]) || $this->hasPath($identityPath)) {
					$identityPath = $base . '_' . $n++;
				}
				$existing[$sourceKey][$fieldName] = true;
				$reserved[$identityPath] = true;
				$toInsert[] = new FieldNode(
					$identityPath,
					$collection,
					$fieldName,
					writable: false,
					sourcePath: $sourcePath,
					public: false,
					sourceLinks: $links,
					origin: $this->origin,
				);
			}
		};

		$queue($this->collection, $represented, $path?->resultLinks() ?? []);
		// A managed computation needs the same source identity as a selected flat field.
		// Only the identity is indexed. The dependencies stay private to the computation.
		foreach ($this->getComputedNodes() as $node) {
			foreach ([$node->getInputs(), $node->getOutputs()] as $fields) {
				foreach ($fields as $field) {
					if ($field->getSelectionPath()) {
						$queue($field->getCollection(), $field->getSourcePath(), $field->getSourceLinks());
					}
				}
			}
		}
		foreach ($sources as $source) {
			if ($source->isFlat()) {
				$queue($source->getCollection(), $source->getPath(), $source->getSourceLinks());
			}
		}

		if ($toInsert !== []) {
			$this->insertAll($toInsert);
		}
	}

	/**
	 * Stage all insertions against touched top-level branches and commit once on success.
	 *
	 * @param list<array{RepresentationNodeInterface, ?non-empty-list<string>}> $entries
	 */
	private function commitInsertions(array $entries): void
	{
		if ($entries === []) {
			return;
		}

		/** @var array<string, RepresentationNodeInterface> $staged */
		$staged = [];
		$hasTop = function (string $key) use (&$staged): bool {
			return array_key_exists($key, $staged) || array_key_exists($key, $this->nodes);
		};
		$getTop = function (string $key) use (&$staged): ?RepresentationNodeInterface {
			return array_key_exists($key, $staged) ? $staged[$key] : ($this->nodes[$key] ?? null);
		};
		$findInTree = static function (string $path) use ($hasTop, $getTop): ?RepresentationNodeInterface {
			if ($hasTop($path)) {
				return $getTop($path);
			}
			$first = strstr($path, '.', true);
			if ($first === false) {
				return null;
			}
			$root = $getTop($first);
			if (! $root instanceof ObjectNode) {
				return null;
			}

			return self::findInObject($root, $path);
		};

		foreach ($entries as [$node, $segments]) {
			if ($node instanceof self) {
				throw new InvalidSchemaException('Cannot insert a RepresentationSchema directly as a child node.');
			}

			if ($segments !== null) {
				foreach ($segments as $segment) {
					if ($segment === '' || str_contains($segment, '.')) {
						throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
					}
				}
				$path = implode('.', $segments);
				if ($node->getPath() !== $path) {
					throw new InvalidSchemaException("Node path '{$node->getPath()}' does not match insertion path '{$path}'.");
				}
			} else {
				$path = $node->getPath();
				if ($path === '') {
					throw new InvalidSchemaException('A representation node needs a non-empty path.');
				}
			}

			if ($segments !== null && count($segments) > 1) {
				if (! $node instanceof ValueNodeInterface) {
					throw new InvalidSchemaException("Node '{$path}' cannot be nested inside a presentation group.");
				}
				$prefix = $segments[0];
				$count = count($segments);
				for ($i = 1; $i < $count; ++$i) {
					$prefix .= '.' . $segments[$i];
					if ($hasTop($prefix)) {
						throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $prefix));
					}
				}
				if ($node instanceof ObjectNode) {
					$this->validateObjectSubtree($node, $hasTop);
				}

				$topKey = $segments[0];
				if (! $hasTop($topKey)) {
					$this->assertGroupDoesNotConflictWithRelation($topKey);
					$staged[$topKey] = $this->wrapInObjects($segments, 1, $node);
				} else {
					$existing = $getTop($topKey);
					if (! $existing instanceof ObjectNode) {
						throw new InvalidSchemaException("Conflicting dotted-key path '{$topKey}'.");
					}
					$staged[$topKey] = $this->insertIntoObjectNode($existing, $segments, 1, $node, $hasTop);
				}

				continue;
			}

			if ($node instanceof ObjectNode) {
				if (str_contains($path, '.')) {
					throw new InvalidSchemaException("Invalid presentation segment '{$path}'.");
				}
				if (! $hasTop($path)) {
					$this->assertGroupDoesNotConflictWithRelation($path);
					$this->validateObjectSubtree($node, $hasTop);
					$staged[$path] = $node;
				} else {
					$existing = $getTop($path);
					if (! $existing instanceof ObjectNode) {
						throw new InvalidSchemaException("Conflicting dotted-key path '{$path}'.");
					}
					$staged[$path] = $this->mergeObjectNode($existing, $node, $hasTop);
				}

				continue;
			}

			if (str_contains($path, '.') && $findInTree($path) !== null) {
				throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $path));
			}
			if ($hasTop($path)) {
				throw new InvalidSchemaException(
					$getTop($path) instanceof ObjectNode
						? "Conflicting dotted-key path '{$path}'."
						: sprintf("Representation schema already contains path '%s'.", $path),
				);
			}
			$staged[$path] = $node;
		}

		foreach ($staged as $topKey => $branch) {
			$this->nodes[$topKey] = $branch;
		}
		$this->invalidateCaches();
	}

	private function assertGroupDoesNotConflictWithRelation(string $topKey): void
	{
		$member = ($this->origin ?? $this->collection)->resolveMember($topKey);
		if ($member instanceof ResolvedMember && $member->member instanceof RelationInterface) {
			throw new InvalidSchemaException("Presentation group '{$topKey}' conflicts with relation '{$topKey}'.");
		}
	}

	/** @param Closure(string): bool $hasTop */
	private function validateObjectSubtree(ObjectNode $node, Closure $hasTop): void
	{
		$prefix = $node->getPath();
		foreach ($node->children as $name => $child) {
			$segment = (string) $name;
			if ($segment === '' || str_contains($segment, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
			}
			$childPath = $prefix . '.' . $segment;
			if (! $child instanceof ValueNodeInterface) {
				throw new InvalidSchemaException("Node '{$childPath}' cannot be nested inside a presentation group.");
			}
			if ($child->getPath() !== $childPath) {
				throw new InvalidSchemaException("Node path '{$child->getPath()}' does not match insertion path '{$childPath}'.");
			}
			if ($hasTop($childPath)) {
				throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $childPath));
			}
			if ($child instanceof ObjectNode) {
				$this->validateObjectSubtree($child, $hasTop);
			}
		}
	}

	/** @param Closure(string): bool $hasTop */
	private function mergeObjectNode(ObjectNode $existing, ObjectNode $incoming, Closure $hasTop): ObjectNode
	{
		if ($incoming->children === []) {
			return $existing;
		}

		$children = $existing->children;
		$prefix = $existing->getPath();
		foreach ($incoming->children as $name => $child) {
			$segment = (string) $name;
			if ($segment === '' || str_contains($segment, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
			}
			$childPath = $prefix . '.' . $segment;
			if (! $child instanceof ValueNodeInterface) {
				throw new InvalidSchemaException("Node '{$childPath}' cannot be nested inside a presentation group.");
			}
			if ($child->getPath() !== $childPath) {
				throw new InvalidSchemaException("Node path '{$child->getPath()}' does not match insertion path '{$childPath}'.");
			}
			if ($hasTop($childPath)) {
				throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $childPath));
			}
			if (! array_key_exists($segment, $children)) {
				if ($child instanceof ObjectNode) {
					$this->validateObjectSubtree($child, $hasTop);
				}
				$children[$segment] = $child;

				continue;
			}

			$current = $children[$segment];
			if ($child instanceof ObjectNode) {
				if (! $current instanceof ObjectNode) {
					throw new InvalidSchemaException("Conflicting dotted-key path '{$childPath}'.");
				}
				$children[$segment] = $this->mergeObjectNode($current, $child, $hasTop);

				continue;
			}

			throw new InvalidSchemaException(
				$current instanceof ObjectNode
					? "Conflicting dotted-key path '{$childPath}'."
					: sprintf("Representation schema already contains path '%s'.", $childPath),
			);
		}

		return new ObjectNode($prefix, $children);
	}

	/**
	 * @param non-empty-list<string> $segments
	 * @param Closure(string): bool $hasTop
	 */
	private function insertIntoObjectNode(
		ObjectNode $existing,
		array $segments,
		int $index,
		ValueNodeInterface $node,
		Closure $hasTop,
	): ObjectNode {
		$segment = $segments[$index];
		$childPath = $existing->getPath() . '.' . $segment;
		$children = $existing->children;

		if ($index === count($segments) - 1) {
			if (! array_key_exists($segment, $children)) {
				$children[$segment] = $node;

				return new ObjectNode($existing->getPath(), $children);
			}
			$current = $children[$segment];
			if ($node instanceof ObjectNode) {
				if (! $current instanceof ObjectNode) {
					throw new InvalidSchemaException("Conflicting dotted-key path '{$childPath}'.");
				}
				$children[$segment] = $this->mergeObjectNode($current, $node, $hasTop);

				return new ObjectNode($existing->getPath(), $children);
			}

			throw new InvalidSchemaException(
				$current instanceof ObjectNode
					? "Conflicting dotted-key path '{$childPath}'."
					: sprintf("Representation schema already contains path '%s'.", $childPath),
			);
		}

		if (! array_key_exists($segment, $children)) {
			$children[$segment] = $this->wrapInObjects($segments, $index + 1, $node);
		} else {
			$current = $children[$segment];
			if (! $current instanceof ObjectNode) {
				throw new InvalidSchemaException("Conflicting dotted-key path '{$childPath}'.");
			}
			$children[$segment] = $this->insertIntoObjectNode($current, $segments, $index + 1, $node, $hasTop);
		}

		return new ObjectNode($existing->getPath(), $children);
	}

	/** @param non-empty-list<string> $segments */
	private function wrapInObjects(array $segments, int $index, ValueNodeInterface $node): ObjectNode
	{
		$wrapped = $node;
		for ($i = count($segments) - 1; $i >= $index; --$i) {
			$parentPath = implode('.', array_slice($segments, 0, $i));
			$wrapped = new ObjectNode($parentPath, [$segments[$i] => $wrapped]);
		}
		assert($wrapped instanceof ObjectNode);

		return $wrapped;
	}

	/** @param array<string, RepresentationNodeInterface> $nodes */
	private static function findInMap(array $nodes, string $path): ?RepresentationNodeInterface
	{
		$first = strstr($path, '.', true);
		if ($first === false) {
			return null;
		}
		$root = $nodes[$first] ?? null;
		if (! $root instanceof ObjectNode) {
			return null;
		}

		return self::findInObject($root, $path);
	}

	private static function findInObject(ObjectNode $root, string $path): ?RepresentationNodeInterface
	{
		$segments = explode('.', $path);
		$current = $root;
		$last = count($segments) - 1;
		for ($i = 1; $i <= $last; ++$i) {
			$child = $current->children[$segments[$i]] ?? null;
			if ($child === null) {
				return null;
			}
			if ($i === $last) {
				return $child;
			}
			if (! $child instanceof ObjectNode) {
				return null;
			}
			$current = $child;
		}

		return null;
	}

	/**
	 * @param array<string, RepresentationNodeInterface> $nodes
	 * @param array<string, RepresentationNodeInterface> $flat
	 */
	private static function collectFlatNodes(array $nodes, array &$flat, bool $includeImplicit): void
	{
		foreach ($nodes as $node) {
			if (! $includeImplicit && $node instanceof FieldNode && ! $node->isPublic()) {
				continue;
			}
			$flat[$node->getPath()] = $node;
			if ($node instanceof ObjectNode) {
				self::collectFlatNodes($node->children, $flat, $includeImplicit);
			}
		}
	}

	/**
	 * @param non-empty-list<string> $prefix
	 * @param array<string, non-empty-list<string>> $paths
	 */
	private static function collectGroupedLeafPaths(ObjectNode $group, array $prefix, array &$paths): void
	{
		foreach ($group->children as $name => $child) {
			$segments = [...$prefix, (string) $name];
			if ($child instanceof ObjectNode) {
				self::collectGroupedLeafPaths($child, $segments, $paths);

				continue;
			}
			if ($child instanceof ValueNodeInterface) {
				$paths[$child->getPath()] = $segments;
			}
		}
	}

	private function invalidateCaches(): void
	{
		$this->publicNodesCache = null;
		$this->flatAllNodesCache = null;
		$this->publicFieldsCache = null;
		$this->groupedPathsCache = null;
		$this->computedNodesCache = null;
		$this->expressionsCache = null;
		$this->sourcesCache = null;
	}

	private function assertMutable(): void
	{
		if ($this->state !== self::OPEN) {
			throw new InvalidSchemaException('Compiled representation schemas are immutable.');
		}
	}
}
