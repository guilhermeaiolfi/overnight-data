<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionUnionType;
use WeakMap;

/**
 * Compilation context passed to {@see SelectionInterface::compile()}.
 *
 * Scoped to a collection, optional relation origin, group prefix, and optional
 * caller-supplied local destination override. All built-in and custom selections
 * compile through this context and are verified against definitions.
 */
final readonly class SelectionContext
{
	/** @var WeakMap<RepresentationNodeInterface, true> */
	private WeakMap $bindings;

	/** @param list<string> $prefix */
	public function __construct(
		private CollectionInterface $collection,
		private ?RelationInterface $origin = null,
		private array $prefix = [],
		private ?string $as = null,
	) {
		$collection->assertBuilt('SelectionContext');
		$this->bindings = new WeakMap();
		foreach ($prefix as $segment) {
			if ($segment === '' || str_contains($segment, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
			}
		}
		if ($as !== null && ($as === '' || ($prefix !== [] && str_contains($as, '.')))) {
			throw new InvalidSchemaException("Invalid selection destination '{$as}'.");
		}
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getOrigin(): ?RelationInterface
	{
		return $this->origin;
	}

	public function field(string|FieldInterface $source, ?string $as = null): FieldNode
	{
		$default = is_string($source) ? $source : $source->getName();
		$local = $this->as ?? $as ?? $default;
		$path = $this->resolveValuePath($local, allowDottedAtRoot: $this->as === null && $as === null);

		return $this->bound(SchemaFields::bindField($this->collection, $this->origin, $source, $path));
	}

	/**
	 * @param array<array-key, string|FieldInterface|SelectionInterface> $children
	 */
	public function object(string $name, array $children): ObjectNode
	{
		$local = $this->as ?? $name;
		if ($local === '' || str_contains($local, '.')) {
			throw new InvalidSchemaException("Invalid presentation group name '{$local}'.");
		}
		if ($this->prefix === []) {
			$member = ($this->origin ?? $this->collection)->resolveMember($local);
			if ($member instanceof ResolvedMember && $member->member instanceof RelationInterface) {
				throw new InvalidSchemaException("Presentation group '{$local}' conflicts with relation '{$local}'.");
			}
		}

		$nextPrefix = [...$this->prefix, $local];
		$resolvedPath = implode('.', $nextPrefix);
		$compiled = [];

		foreach ($children as $key => $child) {
			$childAs = is_string($key) ? $key : null;
			if ($childAs !== null && ($childAs === '' || str_contains($childAs, '.'))) {
				throw new InvalidSchemaException("Invalid child name '{$childAs}' on '{$resolvedPath}'.");
			}
			$childContext = new self($this->collection, $this->origin, $nextPrefix, $childAs);

			if (is_string($child) || $child instanceof FieldInterface) {
				$nodes = [$childContext->field($child)];
			} elseif ($child instanceof SelectionInterface) {
				$nodes = $childContext->compileSelection($child);
			} else {
				$label = (string) $key;

				throw new InvalidSchemaException("Invalid child '{$label}' inside presentation group '{$resolvedPath}'.");
			}

			foreach ($nodes as $node) {
				if (! $node instanceof ValueNodeInterface) {
					throw new InvalidSchemaException("Node '{$node->getPath()}' cannot be nested inside presentation group '{$resolvedPath}'.");
				}
				$childName = substr($node->getPath(), strlen($resolvedPath) + 1);
				if ((string) (int) $childName === $childName) {
					throw new InvalidSchemaException("Invalid child name '{$childName}' on '{$resolvedPath}'.");
				}
				if (isset($compiled[$childName])) {
					throw new InvalidSchemaException("Duplicate child '{$childName}' on '{$resolvedPath}'.");
				}
				$compiled[$childName] = $node;
			}
		}

		return $this->bound(new ObjectNode($resolvedPath, $compiled));
	}

	/**
	 * @param array<array-key, string|FieldInterface|SelectionInterface|array<array-key, mixed>> $children
	 */
	public function relation(string|RelationInterface $relation, array $children, ?string $as = null): AbstractRelationNode
	{
		if ($this->prefix !== []) {
			$group = implode('.', $this->prefix);

			throw new InvalidSchemaException("Relation cannot be nested inside presentation group '{$group}'.");
		}

		$relationName = is_string($relation) ? $relation : $relation->getName();
		$owner = $this->origin ?? $this->collection;
		$result = $owner->resolveMember($relationName);
		$resolved = $result instanceof ResolvedMember ? $result->member : null;
		if (! $resolved instanceof RelationInterface || ($relation instanceof RelationInterface && $relation !== $resolved)) {
			throw new InvalidSchemaException("Unknown relation '{$relationName}' on '{$this->collection->getName()}'.");
		}

		$path = $this->as ?? $as ?? $resolved->getName();
		$this->assertValidRelationPath($path, $resolved->getName());

		$relationPath = $resolved->getRelationPath();
		if ($relationPath->destination !== null) {
			return $this->bound(new RelationNode(
				$path,
				$this->collection,
				$resolved->getName(),
				new RepresentationSchema($relationPath->destination, $children, $resolved),
				origin: $this->origin,
			));
		}

		/** @var list<string> $deferredPaths */
		$deferredPaths = $children;

		return $this->bound(new DeferredRelationNode(
			$path,
			$this->collection,
			$resolved->getName(),
			$deferredPaths,
			origin: $this->origin,
		));
	}

	public function computed(Computed $computed, ?string $as = null): ComputedNode
	{
		$local = $this->as ?? $as ?? $computed->name();
		$path = $this->resolveValuePath($local, allowDottedAtRoot: false);

		$boundInputs = [];
		foreach ($computed->inputs() as $key => $spec) {
			if (! is_string($spec) && ! $spec instanceof FieldInterface) {
				throw new InvalidSchemaException("Invalid input specification for computed '{$path}'.");
			}
			$inputName = is_string($key) ? $key : (is_string($spec) ? $spec : $spec->getName());
			if ($inputName === '' || isset($boundInputs[$inputName])) {
				throw new InvalidSchemaException("Invalid or duplicate input '{$inputName}' for computed '{$path}'.");
			}
			$boundInputs[$inputName] = SchemaFields::bindField($this->collection, $this->origin, $spec, $inputName, private: true);
		}

		$writable = self::hasValidSetter($computed, $path);
		$boundOutputs = [];
		if ($writable) {
			$outputs = $computed->outputs();
			if ($outputs === [] || ! array_is_list($outputs)) {
				throw new InvalidSchemaException("Writable computed '{$path}' must declare a non-empty list of logical output fields.");
			}
			$seenTargets = [];
			foreach ($outputs as $spec) {
				if (! is_string($spec) && ! $spec instanceof FieldInterface) {
					throw new InvalidSchemaException("Invalid output specification for computed '{$path}'.");
				}
				$outputKey = is_string($spec) ? $spec : $spec->getName();
				if ($outputKey === '' || isset($boundOutputs[$outputKey])) {
					throw new InvalidSchemaException("Invalid or duplicate output '{$outputKey}' for computed '{$path}'.");
				}
				$bound = SchemaFields::bindField($this->collection, $this->origin, $spec, $outputKey);
				$targetId = $bound->getSourcePathKey() . "\0" . $bound->getFieldName();
				if (isset($seenTargets[$targetId])) {
					throw new InvalidSchemaException("Duplicate logical output target '{$bound->getFieldName()}' for computed '{$path}'.");
				}
				$seenTargets[$targetId] = true;
				$boundOutputs[$outputKey] = $bound;
			}
		}

		return $this->bound(new ComputedNode($path, $computed, $boundInputs, $boundOutputs, $writable));
	}

	/**
	 * Compile a selection and verify every emitted node against definitions and context constraints.
	 *
	 * @internal
	 * @return list<RepresentationNodeInterface>
	 */
	public function compileSelection(SelectionInterface $selection): array
	{
		$nodes = $selection->compile($this);
		if (! array_is_list($nodes)) {
			throw new InvalidSchemaException(sprintf(
				"Selection '%s' must return an ordered list of representation nodes.",
				$selection::class,
			));
		}

		if ($this->as !== null && count($nodes) !== 1) {
			throw new InvalidSchemaException(sprintf(
				"Aliased selection '%s' must emit exactly one node, got %d.",
				$this->as,
				count($nodes),
			));
		}

		$seen = [];
		foreach ($nodes as $node) {
			if (! $node instanceof RepresentationNodeInterface || ! isset($this->bindings[$node])) {
				throw new InvalidSchemaException(sprintf(
					"Selection '%s' must return nodes created by the supplied context.",
					$selection::class,
				));
			}

			$path = $node->getPath();
			if (isset($seen[$path])) {
				throw new InvalidSchemaException("Selection emitted duplicate path '{$path}'.");
			}
			$seen[$path] = true;
		}

		return $nodes;
	}

	/**
	 * @template T of RepresentationNodeInterface
	 * @param T $node
	 * @return T
	 */
	private function bound(RepresentationNodeInterface $node): RepresentationNodeInterface
	{
		$this->bindings[$node] = true;

		return $node;
	}

	private function resolveValuePath(string $local, bool $allowDottedAtRoot): string
	{
		if ($local === '') {
			throw new InvalidSchemaException('Representation schema path cannot be empty.');
		}

		if ($this->prefix !== []) {
			if (str_contains($local, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '{$local}'.");
			}

			return implode('.', [...$this->prefix, $local]);
		}

		if (! $allowDottedAtRoot && str_contains($local, '.')) {
			throw new InvalidSchemaException("Invalid selection path '{$local}'.");
		}

		if (str_starts_with($local, '.') || str_ends_with($local, '.') || str_contains($local, '..')) {
			throw new InvalidSchemaException("Invalid selection path '{$local}'.");
		}

		return $local;
	}

	private function assertValidRelationPath(string $path, string $relationName): void
	{
		if ($path === '' || str_contains($path, '.')) {
			throw new InvalidSchemaException("Invalid relation path '{$path}'.");
		}

		if ($path !== $relationName) {
			$owner = $this->origin ?? $this->collection;
			if (! preg_match('/^[a-z_][a-z0-9_-]*$/iD', $path) || $owner->resolveMember($path) !== null) {
				throw new InvalidSchemaException("Invalid relation alias '{$path}'.");
			}
		}
	}

	private static function hasValidSetter(Computed $computed, string $path): bool
	{
		/** @var array<class-string<Computed>, bool> $cache */
		static $cache = [];
		$class = $computed::class;
		if (isset($cache[$class])) {
			return $cache[$class];
		}

		$reflection = new ReflectionClass($computed);
		if (! $reflection->hasMethod('set')) {
			return $cache[$class] = false;
		}

		$method = $reflection->getMethod('set');
		if (! $method->isPublic() || $method->isStatic() || $method->isAbstract()) {
			throw new InvalidSchemaException("Computed '{$path}' setter must be a public non-static method.");
		}

		if ($method->getNumberOfParameters() < 1 || $method->getNumberOfRequiredParameters() > 1) {
			throw new InvalidSchemaException("Computed '{$path}' setter must accept one value argument.");
		}

		$returnType = $method->getReturnType();
		if ($returnType !== null) {
			$allowsArray = false;
			if ($returnType instanceof ReflectionNamedType) {
				$allowsArray = in_array($returnType->getName(), ['array', 'mixed'], true);
			} elseif ($returnType instanceof ReflectionUnionType) {
				foreach ($returnType->getTypes() as $part) {
					if ($part instanceof ReflectionNamedType && in_array($part->getName(), ['array', 'mixed'], true)) {
						$allowsArray = true;

						break;
					}
				}
			}
			if (! $allowsArray) {
				throw new InvalidSchemaException("Computed '{$path}' setter must return an array of logical field assignments.");
			}
		}

		return $cache[$class] = true;
	}
}
