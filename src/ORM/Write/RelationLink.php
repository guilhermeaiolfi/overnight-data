<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Record\Record;

final readonly class RelationLink implements RelationMutationInterface
{
	/** @param array<string, mixed> $payload */
	public function __construct(
		public Record $owner,
		public string $relation,
		public Record $target,
		public Origin $origin = Origin::User,
		public array $payload = [],
	) {
	}

	public function getOwner(): Record
	{
		return $this->owner;
	}

	public function getRelation(): string
	{
		return $this->relation;
	}

	public function getOrigin(): Origin
	{
		return $this->origin;
	}

	public function getTargets(): array
	{
		return [$this->target];
	}
}
