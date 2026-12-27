<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Metadata;

use BackedEnum;
use DateTimeInterface;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use stdClass;

/** @internal Immutable class metadata. Dynamic properties belong to individual instances. */
final class ObjectProperties
{
	/** @var array<class-string, self> */
	private static array $classes = [];

	/** @var array<string, ReflectionProperty> */
	public readonly array $declared;
	/** @var array<string, ReflectionProperty> */
	public readonly array $visible;
	/** @var array<string, string> */
	public readonly array $mapFrom;
	/** @var array<string, string> */
	public readonly array $mapTo;
	/** @var array<string, ReflectionProperty> */
	public readonly array $inputs;
	/** @var array<string, ReflectionProperty> */
	private array $outputs = [];

	/** @param object|class-string $target */
	public static function of(object|string $target): self
	{
		$class = is_object($target) ? $target::class : $target;

		return self::$classes[$class] ??= new self(new ReflectionClass($class));
	}

	/** @param ReflectionClass<object> $reflection */
	private function __construct(public readonly ReflectionClass $reflection)
	{
		$declared = $visible = $from = $to = $inputs = $public = [];
		foreach ($reflection->getProperties() as $property) {
			if ($property->isStatic()) {
				continue;
			}
			$name = $property->getName();
			$declared[$name] = $property;
			if (! $property->isPublic()) {
				continue;
			}
			$public[$name] = $property;
			$input = $property->getAttributes(MapFrom::class)[0] ?? null;
			if ($input !== null) {
				$from[$name] = $input->newInstance()->getName();
				$inputs[$from[$name]] ??= $property;
			}
			if ($property->getAttributes(Hidden::class) !== []) {
				continue;
			}
			$visible[$name] = $property;
			$output = $property->getAttributes(MapTo::class)[0] ?? null;
			if ($output !== null) {
				$to[$name] = $output->newInstance()->getName();
			}
			$this->outputs[$to[$name] ?? $name] ??= $property;
		}
		$this->inputs = $inputs + $public;
		$this->declared = $declared;
		$this->visible = $visible;
		$this->mapFrom = $from;
		$this->mapTo = $to;
	}

	public function output(string $name): ?ReflectionProperty
	{
		return $this->outputs[$name] ?? null;
	}

	/** @return class-string|null The single declared DTO class or collection item type, if unambiguous. */
	public static function nestedClass(ReflectionProperty $property, ListItemTypeExtractorInterface $items): ?string
	{
		$type = $property->getType();
		$classes = [];
		$list = $type === null;
		foreach ($type instanceof ReflectionUnionType ? $type->getTypes() : [$type] as $member) {
			if (! $member instanceof ReflectionNamedType) {
				continue;
			}
			$name = $member->getName();
			if ($member->isBuiltin()) {
				$list = $list || $name === 'array' || $name === 'iterable';
			} elseif (self::isDto($name)) {
				$classes[$name] = true;
			}
		}
		if ($classes !== []) {
			return count($classes) === 1 ? array_key_first($classes) : null;
		}

		$item = $list ? $items->extract($property) : null;

		return $item !== null && self::isDto($item) ? $item : null;
	}

	/** @phpstan-assert-if-true class-string $class */
	private static function isDto(string $class): bool
	{
		return $class !== stdClass::class && class_exists($class)
			&& ! is_a($class, DateTimeInterface::class, true)
			&& ! is_a($class, BackedEnum::class, true)
			&& ! is_a($class, RepresentationInterface::class, true);
	}

	public function hasDefault(ReflectionProperty $property): bool
	{
		if ($property->isPromoted()) {
			foreach ($property->getDeclaringClass()->getConstructor()?->getParameters() ?? [] as $parameter) {
				if ($parameter->getName() === $property->getName()) {
					return $parameter->isDefaultValueAvailable();
				}
			}
		}

		return $property->hasDefaultValue();
	}
}
