<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Collection\CollectionInterface;

/**
 * Read-only collection lookup shared by authoring {@see Definitions} and runtime {@see Registry}.
 */
interface CollectionLookupInterface
{
	/** @internal Resolve declared and generated collections. */
	public function resolveCollection(string $name): ?CollectionInterface;

	public function hasCollection(string $name): bool;

	public function getCollection(string $name): ?CollectionInterface;
}
