<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use DateTime;
use DateTimeImmutable;
use ON\Data\Mapper\Exception\MappingException;
use ReflectionClass;
use stdClass;
use UnitEnum;

/** @internal Bounded structural comparison and isolation of managed PHP values. */
final class ValueSnapshot
{
	/** @var array<int, true> Only ancestors are cycles. Shared descendants are values. */
	private array $active = [];
	private int $remaining = 4096;

	private function __construct(private readonly string $path)
	{
	}

	/** Return a strict-comparable tree, with separate tags for arrays and objects. */
	public static function capture(mixed $value, string $path): mixed
	{
		return (new self($path))->visit($value, 0, false);
	}

	/**
	 * @param array<string, mixed> $inputs
	 * @return array<string, mixed>
	 */
	public static function copyInputs(array $inputs, string $path): array
	{
		$copy = new self($path);

		return $copy->children($inputs, 0, true);
	}

	private function visit(mixed $value, int $depth, bool $copy): mixed
	{
		if ($depth > 32 || --$this->remaining < 0) {
			throw new MappingException("Computed '{$this->path}' exceeds the snapshot depth or size limit.");
		}
		if ($value === null || is_scalar($value) || $value instanceof UnitEnum) {
			return $value;
		}
		if (is_array($value)) {
			$items = $this->children($value, $depth, $copy);

			return $copy ? $items : ['array', $items];
		}
		if (! is_object($value)) {
			throw new MappingException("Unsupported resource in computed '{$this->path}'.");
		}

		$class = $value::class;
		if ($class === DateTime::class || $class === DateTimeImmutable::class) {
			if ($copy) {
				return clone $value;
			}

			return [$class, $value->format('U.u'), $value->getTimezone()->getName()];
		}

		$id = spl_object_id($value);
		if (isset($this->active[$id])) {
			throw new MappingException("Recursive object in computed '{$this->path}'.");
		}
		if ($class !== stdClass::class) {
			$type = new ReflectionClass($value);
			do {
				if ($type->isInternal()) {
					throw new MappingException("Opaque {$class} in computed '{$this->path}'.");
				}
			} while ($type = $type->getParentClass());
		}

		$this->active[$id] = true;
		$properties = get_mangled_object_vars($value);
		$items = $this->children($properties, $depth, $copy);
		unset($this->active[$id]);

		if (! $copy) {
			return [$class, $items];
		}
		if ($class === stdClass::class) {
			return (object) $items;
		}
		if ((new ReflectionClass($value))->isReadOnly() && $properties === $items) {
			return $value;
		}

		throw new MappingException("Cannot isolate mutable input {$class} for computed '{$this->path}'.");
	}

	private function children(array $items, int $depth, bool $copy): array
	{
		$result = [];
		foreach ($items as $key => $item) {
			$result[$key] = $this->visit($item, $depth + 1, $copy);
		}

		return $result;
	}
}
