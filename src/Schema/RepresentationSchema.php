<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use function array_key_exists;
use function array_key_last;
use function array_pop;
use function array_slice;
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
	private const SEALED = 1;
	private const RESOLVED = 2;

	/** @var array<string, RepresentationNodeInterface|array<string, mixed>>|null Open tree containing non-ObjectNode leaves and nested group arrays. */
	private ?array $openTree = [];
	/** @var array<string, ObjectNode> Previously compiled groups eligible for identity reuse while open. */
	private array $reusableObjects = [];
	private ?RepresentationIndex $index = null;
	private int $state = self::OPEN;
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
		$index = $this->compileIndex();
		$copy = new self($this->collection, origin: $this->origin);
		$copy->readOnly = $this->readOnly;
		foreach ($index->bindings as $path => $node) {
			if ($node instanceof ObjectNode) {
				$copy->reusableObjects[$path] = $node;
			}
		}

		$nodes = [];
		foreach ($index->publicNodes as $node) {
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
		if ($this->openTree === null) {
			$nextIndex = $this->compileIndex()->withAdditionalFields(...$fields);
			$extended = clone $this;
			$extended->index = $nextIndex;
			$extended->sourcesCache = null;
			$extended->state = self::SEALED;

			return $extended;
		}

		$extended = clone $this;
		$extended->insertAll($fields);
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
		$ops = [];
		$this->flattenOperations($node, $segments, $ops);
		$this->commitOperations($ops);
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
		$ops = [];
		foreach ($nodes as $node) {
			$this->flattenOperations($node, null, $ops);
		}
		$this->commitOperations($ops);
	}

	/** Return a node by path without compiling the full index for open non-group lookups. */
	public function find(string $path): ?RepresentationNodeInterface
	{
		if ($this->index !== null) {
			return $this->index->bindings[$path] ?? null;
		}

		$open = $this->findOpenNode($path);
		if ($open === null || $open instanceof RepresentationNodeInterface) {
			return $open;
		}

		return $this->compileIndex()->bindings[$path] ?? null;
	}

	public function hasPath(string $path): bool
	{
		if ($this->index !== null) {
			return isset($this->index->bindings[$path]);
		}

		return $this->findOpenNode($path) !== null;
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

	/** @return list<FieldNode> */
	public function getFields(?RepresentationFieldRole $role = null, ?bool $writable = null): array
	{
		$fields = [];
		foreach ($this->compileIndex()->bindings as $node) {
			if (! $node instanceof FieldNode) {
				continue;
			}
			if ($role !== null && $node->getRole() !== $role) {
				continue;
			}
			if ($writable !== null && $node->isWritable() !== $writable) {
				continue;
			}
			$fields[] = $node;
		}

		return $fields;
	}

	/** @return array<string, array{int|string, string}> Public path to structural source and logical field. */
	public function getFieldBindings(): array
	{
		return $this->compileIndex()->fieldBindings;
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
		return $this->findTopLevel($path) instanceof RelationNode;
	}

	public function getRelation(string $path): RelationNode
	{
		$node = $this->findTopLevel($path);
		if (! $node instanceof RelationNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain relation path '%s'.", $path));
		}

		return $node;
	}

	/** @return list<RelationNode> */
	public function getRelations(): array
	{
		$relations = [];
		foreach ($this->topLevelNodes() as $node) {
			if ($node instanceof RelationNode) {
				$relations[] = $node;
			}
		}

		return $relations;
	}

	public function hasDeferredRelation(string $path): bool
	{
		return $this->findTopLevel($path) instanceof DeferredRelationNode;
	}

	public function getDeferredRelation(string $path): DeferredRelationNode
	{
		$node = $this->findTopLevel($path);
		if (! $node instanceof DeferredRelationNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain deferred relation path '%s'.", $path));
		}

		return $node;
	}

	/** @return list<DeferredRelationNode> */
	public function getDeferredRelations(): array
	{
		$relations = [];
		foreach ($this->topLevelNodes() as $node) {
			if ($node instanceof DeferredRelationNode) {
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
		foreach ($this->topLevelNodes() as $node) {
			if ($node instanceof AbstractRelationNode) {
				$relations[] = $node;
			}
		}

		return $relations;
	}

	public function hasExpression(string $path): bool
	{
		return $this->find($path) instanceof ExpressionNode;
	}

	public function getExpression(string $path): ExpressionNode
	{
		$node = $this->find($path);
		if (! $node instanceof ExpressionNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain expression path '%s'.", $path));
		}

		return $node;
	}

	/** @return list<ExpressionNode> */
	public function getExpressions(): array
	{
		$expressions = [];
		foreach ($this->compileIndex()->bindings as $node) {
			if ($node instanceof ExpressionNode) {
				$expressions[] = $node;
			}
		}

		return $expressions;
	}

	public function hasComputed(string $path): bool
	{
		return $this->find($path) instanceof ComputedNode;
	}

	public function getComputed(string $path): ComputedNode
	{
		$node = $this->find($path);
		if (! $node instanceof ComputedNode) {
			throw new InvalidSchemaException(sprintf("Representation schema does not contain computed path '%s'.", $path));
		}

		return $node;
	}

	/** @return list<ComputedNode> */
	public function getComputedNodes(): array
	{
		return $this->compileIndex()->computedNodes;
	}

	/**
	 * Indexed public value placements in presentation order: [path, groupedSegments|null, isObject].
	 *
	 * @internal
	 * @return list<array{string, ?non-empty-list<string>, bool}>
	 */
	public function getPublicPlacements(): array
	{
		return $this->compileIndex()->publicPlacements;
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

	/** @return array<string, RepresentationNodeInterface> Selected children in presentation order, excluding implicit keys. */
	public function getNodes(): array
	{
		return $this->compileIndex()->publicNodes;
	}

	/** @return array<string, RepresentationNodeInterface> All bindings, including implicit keys and grouped children. */
	public function getBindings(): array
	{
		return $this->compileIndex()->bindings;
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedPaths(): array
	{
		return $this->compileIndex()->groupedPaths;
	}

	/** @return array<string, non-empty-list<string>> */
	public function getGroupedValuePaths(): array
	{
		return $this->compileIndex()->groupedValuePaths;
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
	public function seal(): void
	{
		if ($this->state !== self::OPEN) {
			return;
		}
		$index = $this->compileIndex();
		$this->openTree = null;
		$this->reusableObjects = [];
		$this->state = self::SEALED;
		$this->sealNestedSchemas($index);
	}

	/** @internal Only the selection resolvers complete a projection, after resolving its children. */
	public function finishProjection(): void
	{
		$this->assertMutable();
		SchemaFields::assembleIdentities($this);
		$index = $this->compileIndex();
		$this->openTree = null;
		$this->reusableObjects = [];
		$this->state = self::RESOLVED;
		$this->sealNestedSchemas($index);
	}

	/** @internal */
	public function isResolved(): bool
	{
		return $this->state === self::RESOLVED;
	}

	private function sealNestedSchemas(RepresentationIndex $index): void
	{
		foreach ($index->nodes as $node) {
			if ($node instanceof RelationNode) {
				$node->getRelatedSchema()->seal();
			}
		}
	}

	/**
	 * @param non-empty-list<string>|null $segments
	 * @param list<array{0: 'group', 1: non-empty-list<string>}|array{0: 'leaf', 1: RepresentationNodeInterface, 2: non-empty-list<string>|null}> $ops
	 */
	private function flattenOperations(RepresentationNodeInterface $node, ?array $segments, array &$ops): void
	{
		if ($node instanceof self) {
			throw new InvalidSchemaException('Cannot insert a RepresentationSchema directly as a child node.');
		}
		if ($node instanceof ObjectNode) {
			$prefix = $segments ?? [$node->getPath()];
			$ops[] = ['group', $prefix];
			foreach ($node->children as $name => $child) {
				$this->flattenOperations($child, [...$prefix, $name], $ops);
			}

			return;
		}

		$ops[] = ['leaf', $node, $segments];
	}

	/**
	 * Stage all operations against touched top-level branches and commit once on success.
	 *
	 * @param list<array{0: 'group', 1: non-empty-list<string>}|array{0: 'leaf', 1: RepresentationNodeInterface, 2: non-empty-list<string>|null}> $ops
	 */
	private function commitOperations(array $ops): void
	{
		if ($ops === []) {
			return;
		}
		$openTree = $this->openTree ?? throw new InvalidSchemaException('Compiled representation schemas are immutable.');
		/** @var array<string, RepresentationNodeInterface|array<string, mixed>> $staged */
		$staged = [];

		$hasTop = static function (string $key) use (&$staged, $openTree): bool {
			return array_key_exists($key, $staged) || array_key_exists($key, $openTree);
		};
		$getTop = static function (string $key) use (&$staged, $openTree): RepresentationNodeInterface|array|null {
			return array_key_exists($key, $staged)
				? $staged[$key]
				: ($openTree[$key] ?? null);
		};
		$hasPath = static function (string $path) use ($hasTop, $getTop): bool {
			if ($hasTop($path)) {
				return true;
			}
			if (! str_contains($path, '.')) {
				return false;
			}
			$segments = explode('.', $path);
			$current = $getTop($segments[0]);
			if (! is_array($current)) {
				return false;
			}
			$last = count($segments) - 1;
			for ($i = 1; $i <= $last; ++$i) {
				$segment = $segments[$i];
				if (! array_key_exists($segment, $current)) {
					return false;
				}
				if ($i === $last) {
					return true;
				}
				$current = $current[$segment];
				if (! is_array($current)) {
					return false;
				}
			}

			return false;
		};

		/**
		 * @param non-empty-list<string> $segments
		 * @return array<string, mixed>
		 */
		$descend = function &(array $segments) use (&$staged, $openTree, $hasTop): array {
			$prefix = '';
			foreach ($segments as $i => $segment) {
				if ($segment === '' || str_contains($segment, '.')) {
					throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
				}
				$prefix = $i === 0 ? $segment : $prefix . '.' . $segment;
				if ($i > 0 && $hasTop($prefix)) {
					throw new InvalidSchemaException("Representation schema already contains path '{$prefix}'.");
				}
			}

			$topKey = $segments[0];
			if (! $hasTop($topKey)) {
				$member = ($this->origin ?? $this->collection)->resolveMember($topKey);
				if ($member instanceof ResolvedMember && $member->member instanceof RelationInterface) {
					throw new InvalidSchemaException("Presentation group '{$topKey}' conflicts with relation '{$topKey}'.");
				}
				$staged[$topKey] = [];
			} elseif (! array_key_exists($topKey, $staged)) {
				$existing = $openTree[$topKey];
				if (! is_array($existing)) {
					throw new InvalidSchemaException("Conflicting dotted-key path '{$topKey}'.");
				}
				$staged[$topKey] = $existing;
			} elseif (! is_array($staged[$topKey])) {
				throw new InvalidSchemaException("Conflicting dotted-key path '{$topKey}'.");
			}

			/** @var array<string, mixed> $cursor */
			$cursor = &$staged[$topKey];
			$count = count($segments);
			$prefix = $topKey;
			for ($i = 1; $i < $count; ++$i) {
				$segment = $segments[$i];
				$prefix .= '.' . $segment;
				if (! array_key_exists($segment, $cursor)) {
					$cursor[$segment] = [];
				} elseif (! is_array($cursor[$segment])) {
					throw new InvalidSchemaException("Conflicting dotted-key path '{$prefix}'.");
				}
				/** @var array<string, mixed> $next */
				$next = &$cursor[$segment];
				$cursor = &$next;
				unset($next);
			}

			return $cursor;
		};

		foreach ($ops as $op) {
			if ($op[0] === 'group') {
				$descend($op[1]);

				continue;
			}

			$node = $op[1];
			$segments = $op[2];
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

			if ($grouped) {
				if ($hasTop($path)) {
					throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $path));
				}
				/** @var non-empty-list<string> $groupPrefix */
				$groupPrefix = array_slice($segments, 0, -1);
				$parent = &$descend($groupPrefix);
				if (array_key_exists($leaf, $parent)) {
					throw new InvalidSchemaException(
						is_array($parent[$leaf])
							? "Conflicting dotted-key path '{$path}'."
							: sprintf("Representation schema already contains path '%s'.", $path),
					);
				}
				$parent[$leaf] = $node;
				unset($parent);

				continue;
			}

			if (str_contains($path, '.') && $hasPath($path)) {
				throw new InvalidSchemaException(sprintf("Representation schema already contains path '%s'.", $path));
			}
			if ($hasTop($leaf)) {
				throw new InvalidSchemaException(
					is_array($getTop($leaf))
						? "Conflicting dotted-key path '{$path}'."
						: sprintf("Representation schema already contains path '%s'.", $path),
				);
			}
			$staged[$leaf] = $node;
		}

		foreach ($staged as $topKey => $branch) {
			$this->openTree[$topKey] = $branch;
		}
		$this->invalidateIndex();
	}

	/** @return RepresentationNodeInterface|array<string, mixed>|null */
	private function findOpenNode(string $path): RepresentationNodeInterface|array|null
	{
		$openTree = $this->openTree;
		if ($openTree === null) {
			return null;
		}
		if (array_key_exists($path, $openTree)) {
			return $openTree[$path];
		}
		if (! str_contains($path, '.')) {
			return null;
		}
		$segments = explode('.', $path);
		$current = $openTree[$segments[0]] ?? null;
		if (! is_array($current)) {
			return null;
		}
		$last = count($segments) - 1;
		for ($i = 1; $i <= $last; ++$i) {
			$segment = $segments[$i];
			if (! array_key_exists($segment, $current)) {
				return null;
			}
			$value = $current[$segment];
			if ($i === $last) {
				/** @var RepresentationNodeInterface|array<string, mixed> $value */
				return $value;
			}
			if (! is_array($value)) {
				return null;
			}
			$current = $value;
		}

		return null;
	}

	/** @return RepresentationNodeInterface|array<string, mixed>|null */
	private function findTopLevel(string $path): RepresentationNodeInterface|array|null
	{
		return $this->index !== null
			? ($this->index->nodes[$path] ?? null)
			: ($this->openTree[$path] ?? null);
	}

	/** @return array<string, RepresentationNodeInterface|array<string, mixed>> */
	private function topLevelNodes(): array
	{
		return $this->index !== null ? $this->index->nodes : ($this->openTree ?? []);
	}

	private function invalidateIndex(): void
	{
		$this->index = null;
		$this->sourcesCache = null;
	}

	private function compileIndex(): RepresentationIndex
	{
		return $this->index ??= RepresentationIndex::build($this->openTree ?? [], $this->reusableObjects);
	}

	private function assertMutable(): void
	{
		if ($this->state !== self::OPEN) {
			throw new InvalidSchemaException('Compiled representation schemas are immutable.');
		}
	}
}
