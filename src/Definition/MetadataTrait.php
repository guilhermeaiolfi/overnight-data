<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Metadata\MetadataMap;

trait MetadataTrait
{
	protected ?MetadataMap $metadataMap = null;

	protected function getMetadataMap(): MetadataMap
	{
		return $this->metadataMap ??= new MetadataMap();
	}

	public function metadata(string $key, mixed $value = null): mixed
	{
		if ($value === null) {
			return $this->metadataMap?->get($key);
		}

		$this->getMetadataMap()->set($key, $value);

		return $this;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	protected function hydrateMetadata(array $state): void
	{
		if (isset($state['metadata']) && is_array($state['metadata']) && $state['metadata'] !== []) {
			$this->metadataMap = new MetadataMap($state['metadata']);
		} else {
			$this->metadataMap = null;
		}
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
