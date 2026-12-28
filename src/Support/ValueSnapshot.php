<?php

declare(strict_types=1);

namespace ON\Data\Support;

use DateTime;
use DateTimeImmutable;
use ON\Data\Support\Exception\ValueSnapshotException;
use ReflectionClass;
use stdClass;
use UnitEnum;

/** @internal Bounded structural comparison and defensive copying of arbitrary PHP values. */
final class ValueSnapshot
{
	/** @var array<int, true> Only ancestors are cycles. Shared descendants are values. */
	private array $active = [];
	private int $remaining = 4096;

	private function __construct()
	{
	}

	/** Return a strict-comparable tree, with separate tags for arrays and objects. */
	public static function capture(mixed $value): mixed
	{
		return (new self())->visit($value, 0, false);
	}

	/** Return a defensively copied value, rejecting mutable non-stdClass objects. */
	public static function copy(mixed $value): mixed
	{
		return (new self())->visit($value, 0, true);
	}

	private function visit(mixed $value, int $depth, bool $copy): mixed
	{
		if ($depth > 32 || --$this->remaining < 0) {
			throw new ValueSnapshotException('Value exceeds the snapshot depth or size limit.');
		}
		if ($value === null || is_scalar($value) || $value instanceof UnitEnum) {
			return $value;
		}
		if (is_array($value)) {
			$items = $this->children($value, $depth, $copy);

			return $copy ? $items : ['array', $items];
		}
		if (! is_object($value)) {
			throw new ValueSnapshotException('Unsupported resource value.');
		}

		$class = $value::class;
		if ($class === DateTimeImmutable::class) {
			if ($copy) {
				return $value;
			}

			return [$class, $value->format('U.u'), $value->getTimezone()->getName()];
		}
		if ($class === DateTime::class) {
			if ($copy) {
				return clone $value;
			}

			return [$class, $value->format('U.u'), $value->getTimezone()->getName()];
		}

		$id = spl_object_id($value);
		if (isset($this->active[$id])) {
			throw new ValueSnapshotException("Recursive object {$class}.");
		}
		$reflection = null;
		if ($class !== stdClass::class) {
			$reflection = new ReflectionClass($value);
			$type = $reflection;
			do {
				if ($type->isInternal()) {
					throw new ValueSnapshotException("Opaque internal object {$class}.");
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
		if ($reflection->isReadOnly() && $properties === $items) {
			return $value;
		}

		throw new ValueSnapshotException("Cannot isolate mutable object {$class}.");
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
