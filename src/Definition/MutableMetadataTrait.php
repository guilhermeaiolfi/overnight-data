<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Metadata\MutableMetadataMap;

/**
 * Mutable authoring metadata capability used by {@see Definitions} and mutable definition nodes.
 */
trait MutableMetadataTrait
{
	use MetadataTrait;

	public function metadata(string $key, mixed $value = null): mixed
	{
		if (func_num_args() < 2) {
			return $this->metadataMap?->get($key);
		}

		$this->getMutableMetadataMap()->set($key, $value);

		return $this;
	}

	protected function getMetadataMap(): MutableMetadataMap
	{
		return $this->getMutableMetadataMap();
	}

	/**
	 * @param array<array-key, mixed> $items
	 */
	protected function createMetadataMap(array $items = []): MutableMetadataMap
	{
		return new MutableMetadataMap($items);
	}

	private function getMutableMetadataMap(): MutableMetadataMap
	{
		if ($this->metadataMap instanceof MutableMetadataMap) {
			return $this->metadataMap;
		}

		$items = $this->metadataMap !== null ? $this->metadataMap->all() : [];

		return $this->metadataMap = new MutableMetadataMap($items);
	}
}
