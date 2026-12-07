<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\Schema\RelationLoadKnowledge;

abstract readonly class RelationChange
{
	public function __construct(
		private RecordSnapshot $owner,
		private string $relationName,
		private RelationLoadKnowledge $loadKnowledge,
	) {
		if (trim($relationName) === '') {
			throw new StateException('Relation name cannot be empty.');
		}
	}

	public function getOwner(): RecordSnapshot
	{
		return $this->owner;
	}

	public function getRelationName(): string
	{
		return $this->relationName;
	}

	public function getLoadKnowledge(): RelationLoadKnowledge
	{
		return $this->loadKnowledge;
	}
}
