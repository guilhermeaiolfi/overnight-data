<?php

declare(strict_types=1);

namespace ON\Data\Definition\Metadata;

use ON\Data\Definition\Internal\PlainData;

/**
 * Mutable authoring metadata container with dot-path writes and plain-data validation.
 */
final class MutableMetadataMap extends MetadataMap
{
	public function set(string $key, mixed $value): self
	{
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
