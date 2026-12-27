<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** @internal Shared field assembly for representation schema compilers. */
final class SchemaFields
{
	/** @param list<array{RelationInterface, string}> $references Explicit references with their query-local names. */
	public static function bindField(
		CollectionInterface $collection,
		?RelationInterface $origin,
		string|FieldInterface $field,
		string $path,
		array $references = [],
		bool $private = false,
	): FieldNode {
		$segments = is_string($field) ? explode('.', $field) : [$field->getName()];
		$name = array_pop($segments);
		$scope = $origin ?? $collection;
		$links = $names = [];
		foreach ($references ?: $segments as $segment) {
			$input = is_string($segment) ? $segment : $segment[0]->getName();
			$result = $scope->resolveMember($input);
			if (! $result instanceof ResolvedMember || ! $result->member instanceof RelationInterface) {
				throw new InvalidSchemaException("Expected a relation at '{$input}' for '{$path}'.");
			}
			$scope = $result->member;
			if (is_string($segment) ? $scope->getCardinality()->isMany() : $scope !== $segment[0]) {
				throw new InvalidSchemaException("Invalid flat source '{$input}' for '{$path}'.");
			}
			$collection = $scope->getRelationPath()->destination ?? throw new InvalidSchemaException("Cannot flatten a row-dependent source at '{$input}'.");
			$links = [...$links, ...$result->via, $scope];
			$names = [...$names, ...RelationPath::names($result->via), is_string($segment) ? $segment : $segment[1]];
		}

		$result = $scope->resolveMember($name);
		$definition = $result instanceof ResolvedMember ? $result->member : null;
		if (! $result instanceof ResolvedMember || ! $definition instanceof FieldInterface || ($field instanceof FieldInterface && $definition !== $field)) {
			throw new InvalidSchemaException("Projection '{$path}' references unknown field '{$name}' on collection '{$collection->getName()}'.");
		}
		if ($result->exposedBy !== null && $links !== []) {
			throw new InvalidSchemaException("Exposed field '{$name}' must be selected on its own relation.");
		}

		$owner = $collection;
		if ($result->exposedBy !== null) {
			$parent = $definition->getParent();
			if (! $parent instanceof CollectionInterface) {
				throw new InvalidSchemaException("Exposed field '{$name}' must belong to a collection.");
			}
			$owner = $parent;
		}

		return new FieldNode(
			$path,
			$owner,
			$name,
			writable: $private ? false : $result->writable,
			sourcePath: [...$names, ...RelationPath::names($result->via)],
			role: $private ? RepresentationFieldRole::Implicit : RepresentationFieldRole::Public,
			sourceLinks: [...$links, ...$result->via],
			origin: $origin,
		);
	}

	/** @return list<FieldNode> */
	public static function defaultFields(CollectionInterface $collection, ?RelationInterface $origin = null): array
	{
		$collection->assertBuilt('SchemaFields::defaultFields()');
		$fields = [];
		foreach ($collection->getFields() as $field) {
			if (! $field->isHidden()) {
				$fields[] = self::bindField($collection, $origin, $field, $field->getName());
			}
		}

		return $fields;
	}

	public static function defaultSchema(CollectionInterface $collection, ?RelationInterface $origin = null): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection, origin: $origin);
		foreach (self::defaultFields($collection, $origin) as $field) {
			$schema->insert($field);
		}
		self::assembleIdentities($schema);

		return $schema;
	}

	public static function assembleIdentities(RepresentationSchema $schema): void
	{
		$path = $schema->getOrigin()?->getRelationPath();
		$represented = $schema->getRepresentedPath();
		self::addIdentity($schema, $schema->getCollection(), $represented, $path?->resultLinks() ?? []);
		// A managed computation needs the same source identity as a selected flat field.
		// Only the identity is indexed. The dependencies stay private to the computation.
		foreach ($schema->getComputedNodes() as $node) {
			foreach ([$node->getInputs(), $node->getOutputs()] as $fields) {
				foreach ($fields as $field) {
					if ($field->getSelectionPath()) {
						self::addIdentity($schema, $field->getCollection(), $field->getSourcePath(), $field->getSourceLinks());
					}
				}
			}
		}
		foreach ($schema->getSources() as $source) {
			if ($source->isFlat()) {
				self::addIdentity($schema, $source->getCollection(), $source->getPath(), $source->getSourceLinks());
			}
		}
	}

	/**
	 * @param list<string> $sourcePath
	 * @param list<RelationInterface> $links
	 */
	private static function addIdentity(RepresentationSchema $schema, CollectionInterface $collection, array $sourcePath, array $links): void
	{
		if (! $collection->hasPrimaryKey()) {
			return;
		}
		foreach ($collection->getPrimaryKey() as $fieldName) {
			if ($schema->hasFieldForSource($sourcePath, $fieldName)) {
				continue;
			}
			$represented = $schema->getRepresentedPath() === $sourcePath;
			$schema->insert(new FieldNode(
				self::identityPath($schema, $represented ? [] : $sourcePath, $fieldName),
				$collection,
				$fieldName,
				writable: false,
				sourcePath: $sourcePath,
				role: RepresentationFieldRole::Implicit,
				sourceLinks: $links,
				origin: $schema->getOrigin(),
			));
		}
	}

	/**
	 * @param list<string> $sourcePath
	 */
	private static function identityPath(RepresentationSchema $schema, array $sourcePath, string $fieldName): string
	{
		$path = $sourcePath === []
			? $fieldName
			: implode('.', [...$sourcePath, $fieldName]);

		if (! $schema->hasPath($path)) {
			return $path;
		}

		$n = 2;
		do {
			$fallback = $path . '_' . $n++;
		} while ($schema->hasPath($fallback));

		return $fallback;
	}
}
