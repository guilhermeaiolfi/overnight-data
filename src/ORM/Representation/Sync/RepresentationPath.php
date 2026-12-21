<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\ORM\Exception\SyncException;
use ReflectionObject;
use ReflectionProperty;
use stdClass;

/** @internal A scalar slot in the existing representation shape. */
final class RepresentationPath
{
	/** @param list<int> $offsets */
	private function __construct(
		private readonly object $owner,
		private readonly string $name,
		private readonly ?ReflectionProperty $property,
		private readonly array $offsets,
		private readonly string $path,
	) {
	}

	public static function find(object $root, string $path, bool $allowMissing): ?self
	{
		$current = $root;
		$remaining = $path;
		$owner = $root;
		$name = $path;
		$property = null;
		$offsets = [];

		while (true) {
			if (is_object($current)) {
				$owner = $current;
				$name = $remaining;
				$property = self::property($owner, $name);
				if ($property === null && ! array_key_exists($name, get_object_vars($owner)) && str_contains($remaining, '.')) {
					[$name, $remaining] = explode('.', $remaining, 2);
					$property = self::property($owner, $name);
				} else {
					$remaining = '';
				}

				$offsets = [];
				if ($property !== null && $property->getAttributes(Hidden::class) !== []) {
					return null;
				}
				$name = $property?->getName() ?? $name;
				$visible = get_object_vars($owner);
				$present = array_key_exists($name, $visible) || ($property?->isInitialized($owner) ?? false);
				if ($remaining === '') {
					return $present || ($allowMissing && ($property !== null || $owner instanceof stdClass))
						? new self($owner, $name, $property, [], $path)
						: null;
				}
				if (! $present) {
					return null;
				}
				$current = $property === null ? $visible[$name] : $property->getValue($owner);
			} elseif (is_array($current)) {
				[$segment, $remaining] = array_pad(explode('.', $remaining, 2), 2, '');
				if (! ctype_digit($segment) || ! array_key_exists((int) $segment, $current)) {
					return null;
				}
				$offset = (int) $segment;
				$offsets[] = $offset;
				if ($remaining === '') {
					return new self($owner, $name, $property, $offsets, $path);
				}
				$current = $current[$offset];
			} else {
				return null;
			}
		}
	}

	private static function property(object $owner, string $name): ?ReflectionProperty
	{
		if ($owner::class === stdClass::class) {
			return null;
		}

		foreach ((new ReflectionObject($owner))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
			if ($property->isStatic() || ! $property->isDefault()) {
				continue;
			}
			$alias = $property->getAttributes(MapTo::class)[0] ?? null;
			if (($alias?->newInstance()->getName() ?? $property->getName()) === $name) {
				return $property;
			}
		}

		return null;
	}

	public function convert(mixed $value): mixed
	{
		return $this->offsets === [] && $this->property !== null
			? PropertyAssignment::convert($this->property, $value)
			: $value;
	}

	public function assertWritable(): void
	{
		if ($this->property?->isReadOnly() && $this->property->isInitialized($this->owner)) {
			throw new SyncException(sprintf("Cannot reconcile initialized readonly path '%s'.", $this->path));
		}
	}

	public function write(mixed $value): void
	{
		if ($this->offsets !== []) {
			$array = $this->property === null ? $this->owner->{$this->name} : $this->property->getValue($this->owner);
			$value = self::replaceOffset($array, $this->offsets, $value);
		}
		if ($this->property === null) {
			$this->owner->{$this->name} = $value;
		} else {
			$this->property->setValue($this->owner, $value);
		}
	}

	/** @param list<int> $offsets */
	private static function replaceOffset(array $array, array $offsets, mixed $value): array
	{
		$offset = array_shift($offsets);
		$array[$offset] = $offsets === [] ? $value : self::replaceOffset($array[$offset], $offsets, $value);

		return $array;
	}
}
