<?php

declare(strict_types=1);

namespace ON\Data\Support;

use DateTimeImmutable;
use ON\Data\Support\Exception\ImmutableValueException;
use ReflectionClass;
use ReflectionReference;
use Throwable;
use UnitEnum;

/**
 * @internal Detach arrays and validate shared values once at ingress.
 * Callers must not invoke __construct() again or add dynamic properties to a validated date.
 */
final class ImmutableValue
{
	public const MAX_DEPTH = 32;

	/** @var array<int, true> Only ancestors are cycles. */
	private array $active = [];
	private int $remaining = 4096;

	private function __construct()
	{
	}

	public static function isolate(mixed $value): mixed
	{
		if ($value === null || is_scalar($value) || $value instanceof UnitEnum) {
			return $value;
		}
		if ($value instanceof DateTimeImmutable) {
			self::assertDate($value);

			return $value;
		}

		return (new self())->visit($value, 0);
	}

	/**
	 * @template K of array-key
	 * @param array<K, mixed> $values
	 * @return array<K, mixed>
	 */
	public static function isolateArray(array $values): array
	{
		$result = [];
		foreach ($values as $key => $value) {
			$result[$key] = self::isolate($value);
		}

		return $result;
	}

	public static function assertDate(DateTimeImmutable $value): void
	{
		$class = $value::class;
		if ($class !== DateTimeImmutable::class) {
			throw new ImmutableValueException("Unsupported date subclass {$class}.");
		}

		try {
			$value->format('U.u');
			$value->getTimezone()->getName();
		} catch (Throwable $error) {
			throw new ImmutableValueException("Malformed date object {$class}.", 0, $error);
		}
		if (get_mangled_object_vars($value) !== []) {
			throw new ImmutableValueException('Unexpected dynamic properties on DateTimeImmutable.');
		}
	}

	private function visit(mixed $value, int $depth): mixed
	{
		if ($depth > self::MAX_DEPTH || --$this->remaining < 0) {
			throw new ImmutableValueException('Value exceeds the depth or size limit.');
		}
		if (is_array($value)) {
			return $this->children($value, $depth);
		}
		if ($value === null || is_scalar($value) || $value instanceof UnitEnum) {
			return $value;
		}
		if ($value instanceof DateTimeImmutable) {
			self::assertDate($value);

			return $value;
		}
		if (! is_object($value)) {
			throw new ImmutableValueException('Unsupported resource value.');
		}

		$class = $value::class;
		$id = spl_object_id($value);
		if (isset($this->active[$id])) {
			throw new ImmutableValueException("Recursive object {$class}.");
		}
		$type = new ReflectionClass($value);
		do {
			if ($type->isInternal() || ! $type->isReadOnly()) {
				throw new ImmutableValueException("Cannot isolate mutable or internal object {$class}.");
			}
			foreach ($type->getProperties() as $property) {
				if (! $property->isStatic() && ! $property->isInitialized($value)) {
					throw new ImmutableValueException("Uninitialized property {$class}::{$property->getName()}.");
				}
			}
		} while ($type = $type->getParentClass());

		$this->active[$id] = true;
		$this->children(get_mangled_object_vars($value), $depth);
		unset($this->active[$id]);

		return $value;
	}

	private function children(array $items, int $depth): array
	{
		$result = [];
		foreach ($items as $key => $item) {
			// A reference beneath a shared object cannot be detached by rebuilding its enclosing array.
			if ($this->active !== [] && ReflectionReference::fromArrayElement($items, $key) !== null) {
				throw new ImmutableValueException('Reference inside a readonly object.');
			}
			$result[$key] = $this->visit($item, $depth + 1);
		}

		return $result;
	}
}
