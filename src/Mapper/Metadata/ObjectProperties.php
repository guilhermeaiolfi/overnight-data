<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Metadata;

use DateTimeInterface;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use stdClass;
use UnitEnum;

/** @internal Immutable class metadata. Dynamic properties belong to individual instances. */
final class ObjectProperties
{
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

		return new self(new ReflectionClass($class));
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
			$key = $to[$name] ?? $name;
			if (isset($this->outputs[$key])) {
				throw new MappingException(sprintf(
					"Ambiguous output '%s' on %s: both \$%s and \$%s expose it.",
					$key,
					$reflection->getName(),
					$this->outputs[$key]->getName(),
					$name,
				));
			}
			$this->outputs[$key] = $property;
		}
		$this->inputs = $inputs + $public;
		$this->declared = $declared;
		$this->visible = $visible;
		$this->mapFrom = $from;
		$this->mapTo = $to;
	}

	public function isVisible(string $name): bool
	{
		if (isset($this->declared[$name])) {
			return isset($this->visible[$name]);
		}
		if (isset($this->outputs[$name])) {
			throw new MappingException("Dynamic property '{$name}' conflicts with a declared output on " . $this->reflection->getName() . '.');
		}

		return true;
	}

	/** @return array<array-key, mixed> Initialized properties with their mapped output names. */
	public function read(object $source): array
	{
		$values = [];
		foreach (get_object_vars($source) as $name => $value) {
			if ($this->isVisible((string) $name)) {
				$values[$this->mapTo[$name] ?? $name] = $value;
			}
		}

		return $values;
	}

	public function output(string $name): ?ReflectionProperty
	{
		return $this->outputs[$name] ?? null;
	}

	/** @return array{class-string, bool}|null Declared DTO class and whether it describes collection items. */
	public static function nestedTarget(ReflectionProperty $property, ListItemTypeExtractorInterface $items): ?array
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
			return count($classes) === 1 ? [array_key_first($classes), false] : null;
		}

		$item = $list ? $items->extract($property) : null;

		return $item !== null && ($item === stdClass::class || self::isDto($item)) ? [$item, true] : null;
	}

	/** @phpstan-assert-if-true class-string $class */
	private static function isDto(string $class): bool
	{
		return $class !== stdClass::class && class_exists($class)
			&& ! is_a($class, DateTimeInterface::class, true)
			&& ! is_a($class, UnitEnum::class, true)
			&& ! is_a($class, RepresentationInterface::class, true);
	}

	public function isReadonlyTarget(): bool
	{
		foreach ($this->declared as $property) {
			if ($property->isPublic() && $property->isReadOnly()) {
				return true;
			}
		}

		return $this->reflection->isReadOnly();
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
