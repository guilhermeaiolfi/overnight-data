<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\ORM\Record\Record;

/** @internal Vínculos inferidos para uma relação que ainda não tinha baseline. */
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
