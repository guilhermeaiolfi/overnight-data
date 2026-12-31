<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Record\Record;

final readonly class RelationReplace implements RelationMutationInterface
{
	/** @param list<Record> $targets */
	public function __construct(
		public Record $owner,
		public string $relation,
		public array $targets,
		public Origin $origin = Origin::User,
		public ?int $submissionPhase = null,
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
		return $this->targets;
	}
}
