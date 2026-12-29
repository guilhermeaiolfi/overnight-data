<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Record\Record;

/** @internal Links inferred for a relation that had no baseline yet. */
final readonly class DiscoveredRelation
{
	/** @param list<Record> $members */
	public function __construct(
		public object $dto,
		public string $property,
		public string $relationName,
		public bool $singular,
		public array $members,
	) {
	}
}
