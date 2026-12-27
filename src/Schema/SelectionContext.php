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

/**
 * Compilation context passed to {@see SelectionInterface::compile()}.
 *
 * Scoped to a collection, optional relation origin, group prefix, and optional
 * caller-supplied local destination override. All built-in and custom selections
 * compile through this context and are verified against definitions.
 */
final readonly class SelectionContext
{
	/** @param list<string> $prefix */
	public function __construct(
		private CollectionInterface $collection,
		private ?RelationInterface $origin = null,
		private array $prefix = [],
		private ?string $as = null,
	) {
		$collection->assertBuilt('SelectionContext');
		foreach ($prefix as $segment) {
			if ($segment === '' || str_contains($segment, '.')) {
				throw new InvalidSchemaException("Invalid presentation segment '{$segment}'.");
			}
		}
		if ($as !== null && ($as === '' || ($prefix !== [] && str_contains($as, '.')))) {
			throw new InvalidSchemaException("Invalid selection destination '{$as}'.");
		}
	}

	public function collection(): CollectionInterface
	{
		return $this->collection;
	}

	public function origin(): ?RelationInterface
	{
		return $this->origin;
	}

	public function field(string|FieldInterface $source, ?string $as = null): FieldNode
	{
		$default = is_string($source) ? $source : $source->getName();
		$local = $this->as ?? $as ?? $default;
		$path = $this->resolveValuePath($local, allowDottedAtRoot: $this->as === null && $as === null);

		return SchemaFields::bindField($this->collection, $this->origin, $source, $path);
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
				if (isset($compiled[$childName])) {
					throw new InvalidSchemaException("Duplicate child '{$childName}' on '{$resolvedPath}'.");
				}
				$compiled[$childName] = $node;
			}
		}

		return new ObjectNode($resolvedPath, $compiled);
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
			return new RelationNode(
				$path,
				$this->collection,
				$resolved->getName(),
				new RepresentationSchema($relationPath->destination, $children, $resolved),
				origin: $this->origin,
			);
		}

		/** @var list<string> $deferredPaths */
		$deferredPaths = $children;

		return new DeferredRelationNode(
			$path,
			$this->collection,
			$resolved->getName(),
			$deferredPaths,
			origin: $this->origin,
		);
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

		return new ComputedNode($path, $computed, $boundInputs, $boundOutputs, $writable);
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
			if (! $node instanceof RepresentationNodeInterface || $node instanceof RepresentationSchema) {
				throw new InvalidSchemaException(sprintf(
					"Selection '%s' returned an unsupported representation node.",
					$selection::class,
				));
			}

			$this->verifyNode($node, $this->as);

			$path = $node->getPath();
			if (isset($seen[$path])) {
				throw new InvalidSchemaException("Selection emitted duplicate path '{$path}'.");
			}
			$seen[$path] = true;
		}

		return $nodes;
	}

	/** @internal Verify an emitted node against definitions, provenance, permissions, and context path rules. */
	public function verifyNode(RepresentationNodeInterface $node, ?string $expectedLocal = null): void
	{
		$path = $node->getPath();
		$local = $this->extractLocalSegment($path, allowDottedAtRoot: $node instanceof FieldNode && $expectedLocal === null);

		if ($expectedLocal !== null && $local !== $expectedLocal) {
			throw new InvalidSchemaException("Node path '{$path}' does not match expected destination '{$expectedLocal}'.");
		}

		if ($node instanceof FieldNode) {
			$this->verifyFieldNode($node);

			return;
		}

		if ($node instanceof ComputedNode) {
			$this->verifyComputedNode($node, $local);

			return;
		}

		if ($node instanceof ObjectNode) {
			$this->verifyObjectNode($node, $local);

			return;
		}

		if ($node instanceof AbstractRelationNode) {
			$this->verifyRelationNode($node);

			return;
		}

		throw new InvalidSchemaException(sprintf("Selection emitted unsupported node type '%s'.", $node::class));
	}

	private function verifyFieldNode(FieldNode $node): void
	{
		if (! $node->isPublic()) {
			throw new InvalidSchemaException("Selection cannot emit implicit field '{$node->getPath()}'.");
		}

		$expected = $this->rebindField($node, private: false);
		if (! self::fieldsEquivalent($node, $expected)) {
			throw new InvalidSchemaException("Field node '{$node->getPath()}' does not match collection definitions.");
		}
	}

	private function verifyComputedNode(ComputedNode $node, string $local): void
	{
		$expected = (new self($this->collection, $this->origin, $this->prefix))->computed($node->getComputed(), $local);
		if ($node->getPath() !== $expected->getPath()
			|| $node->isWritable() !== $expected->isWritable()
			|| ! self::fieldMapsEquivalent($node->getInputs(), $expected->getInputs())
			|| ! self::fieldMapsEquivalent($node->getOutputs(), $expected->getOutputs())) {
			throw new InvalidSchemaException("Computed node '{$node->getPath()}' does not match its declared bindings.");
		}
	}

	private function verifyObjectNode(ObjectNode $node, string $local): void
	{
		if ($this->prefix === []) {
			$member = ($this->origin ?? $this->collection)->resolveMember($local);
			if ($member instanceof ResolvedMember && $member->member instanceof RelationInterface) {
				throw new InvalidSchemaException("Presentation group '{$local}' conflicts with relation '{$local}'.");
			}
		}

		$childContext = new self($this->collection, $this->origin, [...$this->prefix, $local]);
		foreach ($node->children as $childName => $child) {
			if (! is_string($childName) || $childName === '' || str_contains($childName, '.')) {
				throw new InvalidSchemaException("Invalid child name '{$childName}' on '{$node->getPath()}'.");
			}
			if (! $child instanceof ValueNodeInterface) {
				throw new InvalidSchemaException("Node '{$child->getPath()}' cannot be nested inside presentation group '{$node->getPath()}'.");
			}
			$childContext->verifyNode($child, $childName);
		}
	}

	private function verifyRelationNode(AbstractRelationNode $node): void
	{
		if ($this->prefix !== []) {
			$group = implode('.', $this->prefix);

			throw new InvalidSchemaException("Relation '{$node->getPath()}' cannot be nested inside presentation group '{$group}'.");
		}

		if ($node->getOwnerCollection() !== $this->collection) {
			throw new InvalidSchemaException("Relation '{$node->getPath()}' belongs to a different owner collection.");
		}

		if (! $node->isVisible() || $node->shouldSkipWhenMissing() || $node->requiresQueryConstraints()) {
			throw new InvalidSchemaException("Selection cannot inject custom relation rules on '{$node->getPath()}'.");
		}

		$owner = $this->origin ?? $this->collection;
		$result = $owner->resolveMember($node->getRelationName());
		$resolved = $result instanceof ResolvedMember ? $result->member : null;
		if (! $resolved instanceof RelationInterface) {
			throw new InvalidSchemaException("Unknown relation '{$node->getRelationName()}' on '{$this->collection->getName()}'.");
		}

		$expectedLinks = [...$result->via, $resolved];
		if ($node->getSourceLinks() !== $expectedLinks) {
			throw new InvalidSchemaException("Relation '{$node->getPath()}' has forged source links.");
		}

		$this->assertValidRelationPath($node->getPath(), $resolved->getName());

		if ($node instanceof RelationNode) {
			$destination = $resolved->getRelationPath()->destination;
			$relatedSchema = $node->getRelatedSchema();
			if ($destination === null
				|| $relatedSchema->getCollection() !== $destination
				|| $relatedSchema->getOrigin() !== $resolved
				|| ! $relatedSchema->isResolved()
				|| ! $node->hasScalarSelection()) {
				throw new InvalidSchemaException("Relation '{$node->getPath()}' has an invalid related schema.");
			}

			return;
		}

		if (! $node instanceof DeferredRelationNode || $resolved->getRelationPath()->destination !== null) {
			throw new InvalidSchemaException("Relation '{$node->getPath()}' does not match its definition.");
		}
	}

	private function rebindField(FieldNode $node, bool $private): FieldNode
	{
		$selectionPath = $node->getSelectionPath();
		$spec = $selectionPath === null || $selectionPath === []
			? $node->getFieldName()
			: implode('.', [...$selectionPath, $node->getFieldName()]);

		return SchemaFields::bindField($this->collection, $this->origin, $spec, $node->getPath(), private: $private);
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

	private function extractLocalSegment(string $path, bool $allowDottedAtRoot): string
	{
		if ($path === '') {
			throw new InvalidSchemaException('Representation schema path cannot be empty.');
		}

		if ($this->prefix === []) {
			if (! $allowDottedAtRoot && str_contains($path, '.')) {
				throw new InvalidSchemaException("Invalid top-level path '{$path}'.");
			}

			return $path;
		}

		$expectedPrefix = implode('.', $this->prefix) . '.';
		if (! str_starts_with($path, $expectedPrefix)) {
			throw new InvalidSchemaException("Node path '{$path}' does not belong to group '" . implode('.', $this->prefix) . "'.");
		}

		$local = substr($path, strlen($expectedPrefix));
		if ($local === '' || str_contains($local, '.')) {
			throw new InvalidSchemaException("Invalid grouped node path '{$path}'.");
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

	private static function fieldsEquivalent(FieldNode $actual, FieldNode $expected): bool
	{
		return $actual->getPath() === $expected->getPath()
			&& $actual->getCollection() === $expected->getCollection()
			&& $actual->getFieldName() === $expected->getFieldName()
			&& $actual->getSourcePath() === $expected->getSourcePath()
			&& $actual->getSourceLinks() === $expected->getSourceLinks()
			&& $actual->isWritable() === $expected->isWritable()
			&& $actual->getRole() === $expected->getRole()
			&& $actual->shouldSkipWhenMissing() === $expected->shouldSkipWhenMissing();
	}

	/**
	 * @param array<string, FieldNode> $actual
	 * @param array<string, FieldNode> $expected
	 */
	private static function fieldMapsEquivalent(array $actual, array $expected): bool
	{
		if (array_keys($actual) !== array_keys($expected)) {
			return false;
		}

		foreach ($actual as $key => $field) {
			if (! self::fieldsEquivalent($field, $expected[$key])) {
				return false;
			}
		}

		return true;
	}
}
