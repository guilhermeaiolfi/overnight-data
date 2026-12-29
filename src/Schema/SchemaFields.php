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
		$sources = $schema->getSources();
		$existing = [];
		foreach ($sources as $source) {
			$sourceKey = $source->getPathKey();
			foreach ($source->getFields() as $field) {
				$existing[$sourceKey][$field->getFieldName()] = true;
			}
		}

		$reserved = [];
		$toInsert = [];
		$queue = static function (CollectionInterface $collection, array $sourcePath, array $links) use ($schema, $represented, &$existing, &$reserved, &$toInsert): void {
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
				while (isset($reserved[$identityPath]) || $schema->hasPath($identityPath)) {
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
					role: RepresentationFieldRole::Implicit,
					sourceLinks: $links,
					origin: $schema->getOrigin(),
				);
			}
		};

		$queue($schema->getCollection(), $represented, $path?->resultLinks() ?? []);
		// A managed computation needs the same source identity as a selected flat field.
		// Only the identity is indexed. The dependencies stay private to the computation.
		foreach ($schema->getComputedNodes() as $node) {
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
			$schema->insertAll($toInsert);
		}
	}
}
