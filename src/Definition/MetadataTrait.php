<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Internal\MetadataPath;
use ON\Data\Definition\Internal\PlainData;

/**
 * Provides guarded dot-path metadata storage backed by {@see DefinitionNode} values.
 */
trait MetadataTrait
{
	public function getMetadata(string $key, mixed $default = null): mixed
	{
		return MetadataPath::get($this->getArray('metadata'), $key, $default);
	}

	public function hasMetadata(string $key): bool
	{
		return MetadataPath::has($this->getArray('metadata'), $key);
	}

	public function metadata(string $key, mixed $value): static
	{
		$this->assertMutable();
		$sanitized = PlainData::sanitize($value, 'metadata.' . $key);
		$updated = MetadataPath::set($this->getArray('metadata'), $key, $sanitized);
		$this->set('metadata', $updated);

		return $this;
	}

	public function removeMetadata(string $key): static
	{
		$this->assertMutable();
		$current = $this->getArray('metadata');
		if ($current === []) {
			return $this;
		}

		$updated = MetadataPath::remove($current, $key);
		if ($updated === []) {
			return $this->remove('metadata');
		}

		return $this->set('metadata', $updated);
	}
}
