<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Metadata\MetadataMap;
use ON\Data\Support\DefinitionNode;

trait MetadataTrait
{
	protected ?MetadataMap $metadataMap = null;

	protected function getMetadataMap(): MetadataMap
	{
		if ($this->metadataMap !== null) {
			return $this->metadataMap;
		}

		if ($this->isMetadataSealed()) {
			return new MetadataMap([], true);
		}

		return $this->metadataMap = new MetadataMap();
	}

	public function metadata(string $key, mixed $value = null): mixed
	{
		if (func_num_args() < 2) {
			return $this->metadataMap?->get($key);
		}

		$this->assertMetadataMutable();
		$this->getMetadataMap()->set($key, $value);

		return $this;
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

		if ($state['metadata'] !== []) {
			$this->metadataMap = new MetadataMap($state['metadata'], $this->isMetadataSealed());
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

	protected function isMetadataSealed(): bool
	{
		return $this instanceof DefinitionNode && $this->isSealed();
	}

	private function assertMetadataMutable(): void
	{
		if ($this instanceof DefinitionNode) {
			$this->assertMutable('metadata');

			return;
		}

		if ($this->isMetadataSealed()) {
			throw new SealedDefinitionException(sprintf(
				'Cannot mutate sealed runtime %s via metadata(). Edit Definitions and call build() instead.',
				static::class,
			));
		}
	}
}
