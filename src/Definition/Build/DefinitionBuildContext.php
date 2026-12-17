<?php

declare(strict_types=1);

namespace ON\Data\Definition\Build;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;

/**
 * Working build context exposed to relation build steps and build hooks.
 *
 * Wraps the detached working {@see Definitions} graph, never the caller's source.
 */
final class DefinitionBuildContext
{
	private readonly ServiceResolverInterface $services;

	public function __construct(
		private readonly Definitions $definitions,
		?ServiceResolverInterface $services = null,
	) {
		$this->services = $services ?? new SimpleServiceResolver();
	}

	public function getDefinitions(): Definitions
	{
		return $this->definitions;
	}

	public function getServices(): ServiceResolverInterface
	{
		return $this->services;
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
