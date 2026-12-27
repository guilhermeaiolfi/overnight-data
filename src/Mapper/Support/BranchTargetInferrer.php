<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Support;

use DateTimeInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Mapper\Mapper\ObjectMapperOptions;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorChain;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorInterface;
use ON\Data\Mapper\Metadata\ObjectProperties;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use stdClass;
use UnitEnum;

final class BranchTargetInferrer
{
	private readonly ListItemTypeExtractorInterface $listItemTypes;

	public function __construct(
		?ListItemTypeExtractorInterface $listItemTypes = null,
	) {
		$this->listItemTypes = $listItemTypes ?? ListItemTypeExtractorChain::forOperation();
	}

	/**
	 * @return array{target: mixed, collection: bool, arguments: list<mixed>}|null
	 */
	public function inferFromReflection(
		MappingNode $node,
	): ?array {
		$targetProperty = $node->getTargetProperty();
		if ($targetProperty !== null) {
			$target = $this->getTargetPropertyNestedTarget($node, $targetProperty);
			if ($target !== null) {
				return $target;
			}
		}

		$sourceProperty = $node->getSourceProperty();
		if ($sourceProperty !== null) {
			return $this->getSourcePropertyNestedTarget($node, $sourceProperty);
		}

		return null;
	}

	/** Reuse an existing nested target for a partial update. Lists supply a replacement. */
	public function existingTarget(MappingNode $node): object|array|null
	{
		$value = $node->getValue();
		if (! is_array($value) || array_is_list($value)) {
			return null;
		}

		$parent = $node->getParentTarget();
		$key = $node->getMappedSourceName();
		if (is_array($parent)) {
			$current = $parent[$key] ?? null;
		} elseif (is_object($parent)) {
			$property = $node->getTargetProperty();
			if ($property !== null) {
				$current = $property->isInitialized($parent) ? $property->getValue($parent) : null;
			} else {
				$gateway = $node->getOptions()->getGateway();
				$current = (new PropertySnapshot($gateway))->read($parent)[$key] ?? null;
			}
		} else {
			return null;
		}

		return self::isStructuralValue($current) ? $current : null;
	}

	public function inferGenericTarget(mixed $target): mixed
	{
		if (is_array($target)) {
			return [];
		}

		if (self::isStdClassTarget($target)) {
			return stdClass::class;
		}

		return null;
	}

	public static function isStructuralValue(mixed $value): bool
	{
		if ($value === null) {
			return false;
		}

		if (is_array($value)) {
			return true;
		}

		return is_object($value)
			&& ! $value instanceof DateTimeInterface
			&& ! $value instanceof UnitEnum
			&& ! $value instanceof RepresentationInterface;
	}

	/**
	 * Values that rematerialize under a stdClass target when nested object
	 * conversion is disabled: arrays and nested stdClass bags only.
	 */
	public static function isStdClassBagValue(mixed $value): bool
	{
		return is_array($value) || (is_object($value) && $value::class === stdClass::class);
	}

	/**
	 * @param list<mixed> $value
	 */
	public static function isStdClassBagList(array $value): bool
	{
		foreach ($value as $item) {
			if ($item === null) {
				continue;
			}

			if (! self::isStdClassBagValue($item)) {
				return false;
			}
		}

		return true;
	}

	public static function isStdClassTarget(mixed $target): bool
	{
		return (is_object($target) ? $target::class : $target) === stdClass::class;
	}

	/**
	 * @param list<mixed> $arguments
	 *
	 * @return list<mixed>
	 */
	public function replaceDefinitionArguments(
		array $arguments,
		?DefinitionInterface $current,
		DefinitionInterface $replacement,
	): array {
		$replaced = false;
		$result = [];

		foreach ($arguments as $argument) {
			if ($argument instanceof DefinitionInterface) {
				if ($current !== null && $argument === $current && ! $replaced) {
					$result[] = $replacement;
					$replaced = true;
				}

				continue;
			}

			$result[] = $argument;
		}

		if (! $replaced) {
			$result[] = $replacement;
		}

		return $result;
	}

	/**
	 * @return array{target: mixed, collection: bool, arguments: list<mixed>}|null
	 */
	private function getTargetPropertyNestedTarget(
		MappingNode $node,
		ReflectionProperty $property,
	): ?array {
		$type = $property->getType();
		$nested = ObjectProperties::nestedTarget($property, $this->listItemTypes);
		$arguments = $this->withoutDirectDefinitions($node->getArguments());
		if ($nested !== null) {
			[$class, $collection] = $nested;
			if ($collection && $type instanceof ReflectionUnionType && ! is_array($node->getValue())) {
				return null;
			}

			return $node->getValue() instanceof $class ? null : $this->nestedTarget($class, $collection, $arguments);
		}

		if (! $type instanceof ReflectionNamedType) {
			return null;
		}
		$name = $type->getName();

		return match (true) {
			$name === 'array' => $this->nestedTarget([], false, $arguments),
			$name === 'object' => $this->nestedTarget(stdClass::class, false, $arguments),
			! $type->isBuiltin() && ! $node->getValue() instanceof $name => $this->nestedTarget($name, false, $arguments),
			default => null,
		};
	}

	/**
	 * @return array{target: mixed, collection: bool, arguments: list<mixed>}|null
	 */
	private function getSourcePropertyNestedTarget(
		MappingNode $node,
		ReflectionProperty $property,
	): ?array {
		$genericTarget = $this->inferGenericTarget($node->getParentTarget());
		if ($genericTarget === null) {
			return null;
		}

		if (
			$genericTarget === stdClass::class
			&& ! ObjectMapperOptions::fromArguments($node->getArguments())->convertsNestedObjects()
			&& ! $this->shouldRemapUnderStdClass($node->getValue())
		) {
			return null;
		}

		$type = $property->getType();
		if (! $type instanceof ReflectionNamedType) {
			return $this->nestedTarget($genericTarget, false, $node->getArguments());
		}

		if (! $type->isBuiltin()) {
			return $this->nestedTarget($genericTarget, false, $node->getArguments());
		}

		$name = $type->getName();
		if ($name === 'array' || $name === 'iterable') {
			$listTarget = $this->listItemTypes->extract($property);

			if ($name === 'array' || $listTarget !== null) {
				return $this->nestedTarget($genericTarget, $listTarget !== null, $node->getArguments());
			}
		}

		if ($name === 'object') {
			return $this->nestedTarget($genericTarget, false, $node->getArguments());
		}

		return null;
	}

	private function shouldRemapUnderStdClass(mixed $value): bool
	{
		if (is_array($value) && array_is_list($value)) {
			return $value !== [] && self::isStdClassBagList($value);
		}

		return self::isStdClassBagValue($value);
	}

	/**
	 * @param list<mixed> $arguments
	 *
	 * @return array{target: mixed, collection: bool, arguments: list<mixed>}
	 */
	private function nestedTarget(
		mixed $target,
		bool $collection,
		array $arguments,
	): array {
		return [
			'target' => $target,
			'collection' => $collection,
			'arguments' => $arguments,
		];
	}

	/**
	 * @param list<mixed> $arguments
	 *
	 * @return list<mixed>
	 */
	private function withoutDirectDefinitions(array $arguments): array
	{
		return array_values(array_filter(
			$arguments,
			static fn (mixed $argument): bool => ! $argument instanceof DefinitionInterface,
		));
	}
}
