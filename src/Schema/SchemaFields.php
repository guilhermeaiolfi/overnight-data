<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** @internal Shared field assembly for representation schema compilers. */
final class SchemaFields
{
	public static function bindField(CollectionInterface $collection, ?RelationPath $origin, string|FieldInterface $field, string $path): FieldNode
	{
		$segments = is_string($field) ? explode('.', $field) : [$field->getName()];
		$name = array_pop($segments);
		foreach ($segments as $segment) {
			$relation = $collection->getRelation($segment);
			if ($relation === null || $relation->getCardinality()->isMany()) {
				throw new InvalidSchemaException("Expected a to-one source at '{$segment}' for '{$path}'.");
			}
			$collection = (new RelationPath($relation))->resultCollection();
		}

		$source = $segments === [] ? $origin?->fieldSource($name) : null;
		if ($origin !== null && isset($source['role'])) {
			$collection = $source['collection'];
			$segments = $source['role'];
		}
		$definition = $collection->getField($name);
		if ($definition === null || ($field instanceof FieldInterface && $definition !== $field)) {
			throw new InvalidSchemaException("Unknown input '{$name}' for '{$path}'.");
		}

		return new FieldNode($path, $collection, $name, writable: $source['writable'] ?? true, sourcePath: $segments);
	}

	/**
	 * @return list<FieldNode>
	 */
	public static function defaultFields(CollectionInterface $collection): array
	{
		$collection->assertBuilt('SchemaFields::defaultFields()');
		$fields = [];

		foreach ($collection->getFields() as $field) {
			if ($field->isHidden()) {
				continue;
			}

			$fields[] = new FieldNode(
				$field->getName(),
				$collection,
				$field->getName(),
				writable: true,
			);
		}

		return $fields;
	}

	public static function defaultSchema(CollectionInterface $collection): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection);

		foreach (self::defaultFields($collection) as $field) {
			$schema->addField($field);
		}

		self::assemblePrimaryKeyFields($schema, $collection);

		return $schema;
	}

	public static function assembleFlatSourcePrimaryKeys(RepresentationSchema $schema): void
	{
		$seen = [];

		foreach ($schema->getFields() as $field) {
			if ($field->getSourcePath() === []) {
				continue;
			}

			$key = $field->getSourcePathKey();
			if (isset($seen[$key])) {
				continue;
			}

			$seen[$key] = true;
			self::assemblePrimaryKeyFields($schema, $field->getCollection(), $field->getSourcePath());
		}
	}

	/**
	 * @param list<string>|RelationInterface $sourcePath
	 */
	public static function assemblePrimaryKeyFields(
		RepresentationSchema $schema,
		CollectionInterface $collection,
		array|RelationInterface $sourcePath = [],
	): void {
		foreach ($collection->getPrimaryKey() as $fieldName) {
			if ($schema->hasFieldForSource($sourcePath, $fieldName)) {
				continue;
			}

			$schema->addField(new FieldNode(
				self::identityPath($schema, $sourcePath, $fieldName),
				$collection,
				$fieldName,
				writable: false,
				sourcePath: $sourcePath,
				role: RepresentationFieldRole::Implicit,
			));
		}
	}

	/**
	 * @param list<string>|RelationInterface $sourcePath
	 */
	private static function identityPath(RepresentationSchema $schema, array|RelationInterface $sourcePath, string $fieldName): string
	{
		$path = $sourcePath === [] || $sourcePath instanceof RelationInterface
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
