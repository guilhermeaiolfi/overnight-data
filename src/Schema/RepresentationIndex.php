<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use function array_key_exists;
use Closure;
use function implode;
use function is_array;
use ON\Data\Schema\Exception\InvalidSchemaException;
use function sprintf;

/** @internal Immutable compiled index for one RepresentationSchema level. */
final readonly class RepresentationIndex
{
	/**
	 * @param array<string, RepresentationNodeInterface> $nodes Top-level nodes including implicit keys, in insertion order.
	 * @param array<string, RepresentationNodeInterface> $publicNodes Top-level public nodes, excluding implicit fields.
	 * @param array<string, RepresentationNodeInterface> $bindings All bindings in preorder (groups before children).
	 * @param array<string, array{int|string, string}> $fieldBindings Public field paths to source key and logical field name.
	 * @param array<string, non-empty-list<string>> $groupedPaths Grouped paths to explicit segment lists.
	 * @param array<string, non-empty-list<string>> $groupedValuePaths Grouped field and computed paths to explicit segment lists.
	 * @param list<array{string, ?non-empty-list<string>, bool}> $publicPlacements Ordered [path, groupedSegments|null, isObject].
	 * @param list<ComputedNode> $computedNodes All computed nodes in preorder.
	 */
	private function __construct(
		public array $nodes,
		public array $publicNodes,
		public array $bindings,
		public array $fieldBindings,
		public array $groupedPaths,
		public array $groupedValuePaths,
		public array $publicPlacements,
		public array $computedNodes,
	) {
	}

	/**
	 * Compile an open representation tree in a single preorder pass.
	 *
	 * @param array<string, RepresentationNodeInterface|array<string, mixed>> $openTree
	 * @param array<string, ObjectNode> $reusableObjects
	 */
	public static function build(array $openTree, array $reusableObjects = []): self
	{
		/** @var array<string, ?RepresentationNodeInterface> $bindings */
		$bindings = [];
		/** @var array<string, array{int|string, string}> $fieldBindings */
		$fieldBindings = [];
		/** @var array<string, non-empty-list<string>> $groupedPaths */
		$groupedPaths = [];
		/** @var array<string, non-empty-list<string>> $groupedValuePaths */
		$groupedValuePaths = [];
		/** @var list<array{string, ?non-empty-list<string>, bool}> $publicPlacements */
		$publicPlacements = [];
		/** @var list<ComputedNode> $computedNodes */
		$computedNodes = [];

		/** @var Closure(array<string, RepresentationNodeInterface|array<string, mixed>>, list<string>): array<string, RepresentationNodeInterface> $walk */
		$walk = static function (array $entries, array $prefix) use (
			&$walk,
			&$bindings,
			&$fieldBindings,
			&$groupedPaths,
			&$groupedValuePaths,
			&$publicPlacements,
			&$computedNodes,
			$reusableObjects,
		): array {
			$nodes = [];
			foreach ($entries as $name => $entry) {
				$segments = [...$prefix, $name];
				$path = $prefix === [] ? $name : implode('.', $segments);
				$groupedSegments = $prefix !== [] ? $segments : null;
				if ($groupedSegments !== null) {
					$groupedPaths[$path] = $groupedSegments;
				}

				if (is_array($entry)) {
					// Reserve preorder position before descending into group children.
					$bindings[$path] = null;
					$publicPlacements[] = [$path, $groupedSegments, true];
					/** @var array<string, RepresentationNodeInterface|array<string, mixed>> $entry */
					/** @var array<string, ValueNodeInterface> $children */
					$children = $walk($entry, $segments);
					$reusable = $reusableObjects[$path] ?? null;
					$node = $reusable !== null && $reusable->children === $children
						? $reusable
						: new ObjectNode($path, $children);
				} else {
					assert(! $entry instanceof ObjectNode);
					$node = $entry;
					if ($node instanceof ValueNodeInterface) {
						if ($node instanceof FieldNode) {
							if ($groupedSegments !== null) {
								$groupedValuePaths[$path] = $groupedSegments;
							}
							if ($node->isPublic()) {
								$fieldBindings[$path] = [$node->getSourcePathKey(), $node->getFieldName()];
								$publicPlacements[] = [$path, $groupedSegments, false];
							}
						} elseif ($node instanceof ComputedNode) {
							if ($groupedSegments !== null) {
								$groupedValuePaths[$path] = $groupedSegments;
							}
							$computedNodes[] = $node;
							if ($node->isPublic()) {
								$publicPlacements[] = [$path, $groupedSegments, false];
							}
						} elseif ($node->isPublic()) {
							$publicPlacements[] = [$path, $groupedSegments, false];
						}
					}
				}

				$nodes[$name] = $bindings[$path] = $node;
			}

			return $nodes;
		};

		$nodes = $walk($openTree, []);
		$publicNodes = [];
		foreach ($nodes as $name => $node) {
			if (! $node instanceof FieldNode || $node->isPublic()) {
				$publicNodes[$name] = $node;
			}
		}

		/** @var array<string, RepresentationNodeInterface> $bindings */
		return new self(
			$nodes,
			$publicNodes,
			$bindings,
			$fieldBindings,
			$groupedPaths,
			$groupedValuePaths,
			$publicPlacements,
			$computedNodes,
		);
	}

	/** Return a new index with extra top-level fields appended atomically. */
	public function withAdditionalFields(FieldNode ...$fields): self
	{
		if ($fields === []) {
			return $this;
		}

		$nodes = $this->nodes;
		$publicNodes = $this->publicNodes;
		$bindings = $this->bindings;
		$fieldBindings = $this->fieldBindings;
		$publicPlacements = $this->publicPlacements;

		foreach ($fields as $field) {
			$path = $field->getPath();
			if ($path === '') {
				throw new InvalidSchemaException('A representation node needs a non-empty path.');
			}
			if (array_key_exists($path, $bindings)) {
				throw new InvalidSchemaException(
					$bindings[$path] instanceof ObjectNode
						? "Conflicting dotted-key path '{$path}'."
						: sprintf("Representation schema already contains path '%s'.", $path),
				);
			}
			$nodes[$path] = $bindings[$path] = $field;
			if ($field->isPublic()) {
				$publicNodes[$path] = $field;
				$fieldBindings[$path] = [$field->getSourcePathKey(), $field->getFieldName()];
				$publicPlacements[] = [$path, null, false];
			}
		}

		return new self(
			$nodes,
			$publicNodes,
			$bindings,
			$fieldBindings,
			$this->groupedPaths,
			$this->groupedValuePaths,
			$publicPlacements,
			$this->computedNodes,
		);
	}
}
