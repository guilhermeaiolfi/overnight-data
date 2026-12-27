<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\MapperManager;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorChain;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorInterface;
use ON\Data\Mapper\Metadata\ObjectProperties;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\RepresentationSchema;
use ReflectionClass;
use ReflectionProperty;
use stdClass;

/**
 * Compiles a DTO class into a structural {@see RepresentationSchema} against a
 * root collection using public properties, {@see MapFrom}, {@see Hidden}, and
 * nested class types, {@see MapCollection}, or docblock list types.
 *
 * Returns null when the class has no declared visible public properties (such as
 * {@see stdClass} or a private-property class backed by a custom mapper).
 */
final class ClassRepresentationSchemaCompiler
{
	private readonly ListItemTypeExtractorInterface $listItemTypes;

	private readonly MapperManager $manager;

	public function __construct(?ListItemTypeExtractorInterface $listItemTypes = null, ?MapperManager $manager = null)
	{
		$this->manager = $manager ?? Mapping::getDefaultGateway()->getMapperManager();
		$this->listItemTypes = $listItemTypes ?? ListItemTypeExtractorChain::forOperation();
	}

	/**
	 * @param class-string|ReflectionClass<object> $class
	 */
	public function compile(CollectionInterface $collection, string|ReflectionClass $class): ?RepresentationSchema
	{
		$collection->assertBuilt('ClassRepresentationSchemaCompiler::compile()');
		$properties = $this->manager->properties(is_string($class) ? $class : $class->getName());
		if ($properties->reflection->getName() === stdClass::class) {
			return null;
		}

		$children = $this->children($collection, $properties, [
			$this->stackKey($collection, $properties->reflection->getName()) => true,
		]);

		return $children === null ? null : new RepresentationSchema($collection, $children);
	}

	/**
	 * @param array<string, true> $visited
	 * @return array<string, string|array>|null
	 */
	private function children(
		CollectionInterface $collection,
		ObjectProperties $properties,
		array $visited,
		?RelationInterface $origin = null,
	): ?array {
		if ($properties->visible === []) {
			return null;
		}

		$children = [];

		foreach ($properties->visible as $property) {
			$selection = $this->propertySelection($collection, $origin, $properties, $property, $visited);
			if ($selection === null) {
				continue;
			}
			[$path, $child] = $selection;
			if (isset($children[$path])) {
				throw new InvalidSchemaException("Representation schema already contains path '{$path}'.");
			}
			$children[$path] = $child;
		}

		if ($children === []) {
			throw new InvalidSchemaException(sprintf(
				"DTO class '%s' has no properties matching any field or relation on collection '%s'.",
				$properties->reflection->getName(),
				$collection->getName(),
			));
		}

		return $children;
	}

	/**
	 * @param array<string, true> $visited
	 * @return array{string, string|array}|null
	 */
	private function propertySelection(
		CollectionInterface $collection,
		?RelationInterface $origin,
		ObjectProperties $properties,
		ReflectionProperty $property,
		array $visited,
	): ?array {
		$propertyName = $property->getName();
		$mapFrom = $properties->mapFrom[$propertyName] ?? null;
		$mapTo = $properties->mapTo[$propertyName] ?? null;
		$hasExplicitMapFrom = $mapFrom !== null;
		$sourceSpec = $hasExplicitMapFrom ? trim($mapFrom) : $propertyName;

		if ($sourceSpec === '') {
			throw new InvalidSchemaException(sprintf(
				"Property '%s::\$%s' has an empty MapFrom path.",
				$properties->reflection->getName(),
				$propertyName,
			));
		}

		// Use MapTo when it mirrors a non-dotted MapFrom so
		// both mapping directions use the same projection path.
		$path = ($mapTo !== null && $hasExplicitMapFrom && $mapTo === $sourceSpec && ! str_contains($sourceSpec, '.'))
			? $mapTo
			: $propertyName;

		if (str_contains($sourceSpec, '.')) {
			return [$path, $sourceSpec];
		}

		$result = ($origin ?? $collection)->resolveMember($sourceSpec);
		$member = $result instanceof ResolvedMember ? $result->member : null;
		if ($member instanceof FieldInterface) {
			return [$path, $sourceSpec];
		}

		if ($member instanceof RelationInterface) {
			return [$path, $this->relationChildren($properties->reflection->getName(), $property, $path, $member, $visited)];
		}

		if ($hasExplicitMapFrom || ! $properties->hasDefault($property)) {
			throw new InvalidSchemaException(sprintf(
				"DTO property '%s::\$%s' mapped from '%s' does not match any field or relation on collection '%s'.",
				$properties->reflection->getName(),
				$propertyName,
				$sourceSpec,
				$collection->getName(),
			));
		}

		return null;
	}

	/**
	 * @param array<string, true> $visited
	 */
	private function relationChildren(
		string $class,
		ReflectionProperty $property,
		string $path,
		RelationInterface $relation,
		array $visited,
	): array {
		$relationName = $relation->getName();
		if ($path !== $relationName) {
			throw new InvalidSchemaException(sprintf(
				"DTO property '%s::\$%s' cannot alias relation '%s' as '%s'; relation properties must match the relation name.",
				$class,
				$property->getName(),
				$relationName,
				$path,
			));
		}

		$targetCollection = RelationTarget::requireFixed($relation)->getCollection();
		$nestedClass = ObjectProperties::nestedTarget($property, $this->listItemTypes)[0] ?? null;

		if ($nestedClass !== null && $nestedClass !== stdClass::class) {
			$key = $this->stackKey($targetCollection, $nestedClass);
			if (isset($visited[$key])) {
				throw new InvalidSchemaException(sprintf(
					"Cyclic DTO relation projection detected at '%s::\$%s' -> '%s' on collection '%s'.",
					$class,
					$property->getName(),
					$nestedClass,
					$targetCollection->getName(),
				));
			}

			return $this->children($targetCollection, $this->manager->properties($nestedClass), $visited + [$key => true], $relation)
				?? $targetCollection->getVisibleFields();
		}

		return $targetCollection->getVisibleFields();
	}

	private function stackKey(CollectionInterface $collection, string $class): string
	{
		return $collection->getName() . ':' . $class;
	}
}
