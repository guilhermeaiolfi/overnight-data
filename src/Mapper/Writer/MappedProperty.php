<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Writer;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapper\ArrayMapperOptions;
use ON\Data\Mapper\Metadata\ObjectProperties;
use ON\Data\Mapper\Policy\RejectUnknownKeysPolicy;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use TypeError;

/** @internal One property addressed by its mapped output name, optionally inside a group. */
final readonly class MappedProperty
{
	public ?ReflectionProperty $property;

	/** @param list<string> $offsets */
	public function __construct(
		public object $target,
		public string $name,
		private array $offsets = [],
	) {
		$this->property = ObjectProperties::of($target)->output($name);
	}

	/** @param list<string> $segments Only declared groups have more than one segment. */
	public static function resolve(object $target, string $name, array $segments = []): ?self
	{
		$current = $target;
		$offsets = [];
		foreach ($segments as $segment) {
			if (is_object($current)) {
				$target = $current;
				$name = $segment;
				$offsets = [];
				$actual = ObjectProperties::of($target)->output($name)?->getName() ?? $name;
				$current = $target->{$actual} ?? null;
			} elseif (is_array($current)) {
				$offsets[] = $segment;
				$current = $current[$segment] ?? null;
			} else {
				return null;
			}
		}

		return new self($target, $name, $offsets);
	}

	public function isReadOnly(): bool
	{
		return $this->property?->isReadOnly() ?? false;
	}

	public function isUninitialized(): bool
	{
		return $this->property !== null && ! $this->property->isInitialized($this->target);
	}

	public function allowsNull(): bool
	{
		return $this->offsets !== [] || $this->property?->getType()?->allowsNull() !== false;
	}

	public function matches(mixed $value): bool
	{
		if ($this->isUninitialized()) {
			return false;
		}
		$current = $this->property?->getValue($this->target);
		foreach ($this->offsets as $offset) {
			if (! is_array($current) || ! array_key_exists($offset, $current)) {
				return false;
			}
			$current = $current[$offset];
		}

		return $current === $value;
	}

	public function write(mixed $value, ConversionGateway $gateway): void
	{
		if ($this->offsets !== []) {
			$name = $this->property?->getName() ?? $this->name;
			$group = $this->target->{$name};
			$entry = &$group;
			foreach ($this->offsets as $offset) {
				$entry = &$entry[$offset];
			}
			$entry = $value;
			$value = $group;
		}

		map([$this->name => $value], gateway: $gateway)
			->args($this, new ArrayMapperOptions(expandDottedKeys: false))
			->unknownKeyPolicy(RejectUnknownKeysPolicy::class)
			->shallow()->to($this->target);
	}

	/** Preview PHP assignment without mutating the object or running its constructor. */
	public function preview(mixed $value): mixed
	{
		$property = $this->property;
		if ($property === null || $this->offsets !== []) {
			return $value;
		}
		$type = $property->getType();
		if ($type === null || self::accepts($type, $value, $property)) {
			return $value;
		}

		$types = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
		$scalars = [];
		foreach ($types as $member) {
			if ($member instanceof ReflectionNamedType) {
				$scalars[$member->getName()] = true;
			}
		}

		// PHP prefers the numeric string's own numeric type in an int|float union.
		if (isset($scalars['int'], $scalars['float']) && is_string($value) && is_numeric($value)) {
			$value += 0;

			return $value;
		}

		$coercions = [
			'int' => static fn (int $v): int => $v,
			'float' => static fn (float $v): float => $v,
			'string' => static fn (string $v): string => $v,
			'bool' => static fn (bool $v): bool => $v,
		];
		foreach (array_intersect_key($coercions, $scalars) as $coerce) {
			try {
				return (new ReflectionFunction($coerce))->invoke($value);
			} catch (TypeError) {
				// Union assignment tries the next compatible scalar type.
			}
		}

		throw new MappingException(sprintf(
			"Cannot assign %s::\$%s of type %s with a %s value.",
			$property->getDeclaringClass()->getName(),
			$property->getName(),
			$type,
			get_debug_type($value),
		));
	}

	private static function accepts(ReflectionType $type, mixed $value, ReflectionProperty $property): bool
	{
		if ($value === null) {
			return $type->allowsNull();
		}
		if ($type instanceof ReflectionUnionType) {
			foreach ($type->getTypes() as $member) {
				if (self::accepts($member, $value, $property)) {
					return true;
				}
			}

			return false;
		}
		if ($type instanceof ReflectionIntersectionType) {
			foreach ($type->getTypes() as $member) {
				if (! self::accepts($member, $value, $property)) {
					return false;
				}
			}

			return true;
		}
		if (! $type instanceof ReflectionNamedType) {
			return false;
		}

		$name = $type->getName();

		return match ($name) {
			'mixed' => true,
			'array' => is_array($value),
			'iterable' => is_iterable($value),
			'object' => is_object($value),
			'bool' => is_bool($value),
			'true' => $value === true,
			'false' => $value === false,
			'int' => is_int($value),
			'float' => is_float($value),
			'string' => is_string($value),
			'self' => is_object($value) && is_a($value, $property->getDeclaringClass()->getName()),
			'parent' => is_object($value) && is_a($value, get_parent_class($property->getDeclaringClass()->getName()) ?: ''),
			default => is_object($value) && is_a($value, $name),
		};
	}
}
