<?php

declare(strict_types=1);

namespace ON\Data\Definition\Metadata;

use ArrayIterator;
use IteratorAggregate;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Internal\PlainData;
use Traversable;

/**
 * Object-owned metadata container with dot-path lookup and plain-data validation.
 *
 * @implements IteratorAggregate<string, mixed>
 */
final class MetadataMap implements IteratorAggregate
{
	/** @var array<string, mixed> */
	private array $items = [];

	private readonly bool $sealed;

	/**
	 * @param array<array-key, mixed> $items
	 */
	public function __construct(array $items = [], bool $sealed = false)
	{
		$this->sealed = $sealed;
		if ($items !== []) {
			/** @var array<string, mixed> $sanitized */
			$sanitized = PlainData::sanitizeArray($items, 'metadata');
			$this->items = $sanitized;
		}
	}

	public function get(string $key, mixed $default = null): mixed
	{
		if (array_key_exists($key, $this->items)) {
			return $this->items[$key];
		}

		if (! str_contains($key, '.')) {
			return $default;
		}

		$current = $this->items;
		foreach (explode('.', $key) as $segment) {
			if (! is_array($current) || ! array_key_exists($segment, $current)) {
				return $default;
			}

			$current = $current[$segment];
		}

		return $current;
	}

	public function has(string $key): bool
	{
		if ($this->items === []) {
			return false;
		}

		if (array_key_exists($key, $this->items)) {
			return true;
		}

		if (! str_contains($key, '.')) {
			return false;
		}

		$current = $this->items;
		foreach (explode('.', $key) as $segment) {
			if (! is_array($current) || ! array_key_exists($segment, $current)) {
				return false;
			}

			$current = $current[$segment];
		}

		return true;
	}

	public function set(string $key, mixed $value): self
	{
		if ($this->sealed) {
			throw new SealedDefinitionException('Cannot mutate sealed runtime metadata. Edit Definitions and call build() instead.');
		}

		$sanitized = PlainData::sanitize($value, 'metadata.' . $key);

		if (array_key_exists($key, $this->items) || ! str_contains($key, '.')) {
			$this->items[$key] = $sanitized;

			return $this;
		}

		/** @var array<string, mixed> $updated */
		$updated = self::setPath($this->items, explode('.', $key), 0, $sanitized);
		$this->items = $updated;

		return $this;
	}

	public function remove(string $key): self
	{
		if ($this->sealed) {
			throw new SealedDefinitionException('Cannot mutate sealed runtime metadata. Edit Definitions and call build() instead.');
		}

		if (array_key_exists($key, $this->items)) {
			unset($this->items[$key]);

			return $this;
		}

		if (! str_contains($key, '.')) {
			return $this;
		}

		/** @var array<string, mixed> $updated */
		$updated = self::removePath($this->items, explode('.', $key), 0);
		$this->items = $updated;

		return $this;
	}

	public function isEmpty(): bool
	{
		return $this->items === [];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array
	{
		return $this->items;
	}

	/**
	 * @return Traversable<string, mixed>
	 */
	public function getIterator(): Traversable
	{
		return new ArrayIterator($this->items);
	}

	/**
	 * @param array<array-key, mixed> $items
	 * @param list<string> $segments
	 * @return array<array-key, mixed>
	 */
	private static function setPath(array $items, array $segments, int $index, mixed $value): array
	{
		$segment = $segments[$index];
		if ($index === count($segments) - 1) {
			$items[$segment] = $value;

			return $items;
		}

		$next = isset($items[$segment]) && is_array($items[$segment]) ? $items[$segment] : [];
		$items[$segment] = self::setPath($next, $segments, $index + 1, $value);

		return $items;
	}

	/**
	 * @param array<array-key, mixed> $items
	 * @param list<string> $segments
	 * @return array<array-key, mixed>
	 */
	private static function removePath(array $items, array $segments, int $index): array
	{
		$segment = $segments[$index];
		if (! array_key_exists($segment, $items)) {
			return $items;
		}

		if ($index === count($segments) - 1) {
			unset($items[$segment]);

			return $items;
		}

		if (! is_array($items[$segment])) {
			return $items;
		}

		$items[$segment] = self::removePath($items[$segment], $segments, $index + 1);

		return $items;
	}
}
