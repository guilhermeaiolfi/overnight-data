<?php

declare(strict_types=1);

namespace ON\Data\Definition\Build;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;

/**
 * Working build context exposed to relation build steps and build hooks.
 *
 * Wraps the detached working {@see Definitions} graph, never the caller's source.
 */
final class DefinitionBuildContext
{
	public function __construct(
		private readonly Definitions $definitions,
	) {
	}

	public function getDefinitions(): Definitions
	{
		return $this->definitions;
	}

	/** Reuse an explicit collection unchanged or create an internal collection. */
	public function ensureCollection(string $name): Collection
	{
		return $this->getCollection($name) ?? $this->definitions->collection($name)->markGenerated();
	}

	public function hasCollection(string $name): bool
	{
		return $this->definitions->hasCollection($name);
	}

	public function getCollection(string $name): ?Collection
	{
		return $this->definitions->getCollection($name);
	}

	/**
	 * @return array<string, Collection>
	 */
	public function getCollections(): array
	{
		return $this->definitions->getCollections();
	}
}
