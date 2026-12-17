<?php

declare(strict_types=1);

namespace ON\Data\Definition\Build;

use ON\Data\Definition\Collection\MutableCollection;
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

	public function hasCollection(string $name): bool
	{
		return $this->definitions->hasCollection($name);
	}

	public function getCollection(string $name): ?MutableCollection
	{
		return $this->definitions->getCollection($name);
	}

	/**
	 * @return array<string, MutableCollection>
	 */
	public function getCollections(): array
	{
		return $this->definitions->getCollections();
	}
}
