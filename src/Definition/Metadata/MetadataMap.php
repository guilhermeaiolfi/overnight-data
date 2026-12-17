<?php

declare(strict_types=1);

namespace ON\Data\Definition\Metadata;

use ArrayIterator;
use IteratorAggregate;
use ON\Data\Definition\Internal\PlainData;
use Traversable;

/**
 * Structurally read-only object-owned metadata container with dot-path lookup.
 *
 * @implements IteratorAggregate<string, mixed>
 */
class MetadataMap implements IteratorAggregate
{
	/** @var array<string, mixed> */
	protected array $items = [];

	/**
	 * @param array<array-key, mixed> $items
	 */
	public function __construct(array $items = [])
	{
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
}
