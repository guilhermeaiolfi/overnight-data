<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Metadata\MetadataMap;

/**
 * Structurally read-only metadata access shared by runtime definition nodes and {@see Registry}.
 */
trait MetadataTrait
{
	protected ?MetadataMap $metadataMap = null;

	public function metadata(string $key): mixed
	{
		return $this->metadataMap?->get($key);
	}

	protected function getMetadataMap(): MetadataMap
	{
		return $this->metadataMap ?? new MetadataMap();
	}

	/**
	 * @param array<array-key, mixed> $items
	 */
	protected function createMetadataMap(array $items = []): MetadataMap
	{
		return new MetadataMap($items);
	}

	/**
	 * @param array<string, mixed> $state
	 */
	protected function hydrateMetadata(array $state): void
	{
		if (! array_key_exists('metadata', $state) || $state['metadata'] === null) {
			$this->metadataMap = null;

			return;
		}

		if (! is_array($state['metadata'])) {
			throw new InvalidDefinitionDataException('Stored metadata must be an array.');
		}

		$this->metadataMap = $state['metadata'] !== []
			? $this->createMetadataMap($state['metadata'])
			: null;
	}

	/**
	 * @return array<string, mixed>
	 */
	protected function exportMetadata(): array
	{
		return $this->metadataMap !== null ? $this->metadataMap->all() : [];
	}

	protected function hasMetadata(): bool
	{
		return $this->metadataMap !== null && ! $this->metadataMap->isEmpty();
	}
}
