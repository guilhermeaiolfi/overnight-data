<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\Schema\RelationLoadKnowledge;

final readonly class ToOneRelationChange extends RelationChange
{
	public function __construct(
		RecordSnapshot $owner,
		string $relationName,
		private ?RecordSnapshot $baselineTarget,
		private ?RecordSnapshot $target,
		RelationLoadKnowledge $loadKnowledge,
	) {
		parent::__construct($owner, $relationName, $loadKnowledge);
	}

	public function getBaselineTarget(): ?RecordSnapshot
	{
		return $this->baselineTarget;
	}

	public function getTarget(): ?RecordSnapshot
	{
		return $this->target;
	}

	public function hasTarget(): bool
	{
		return $this->target !== null;
	}

	public function isBaselineKnown(): bool
	{
		return $this->getLoadKnowledge() === RelationLoadKnowledge::Full;
	}

	public function isUnloaded(): bool
	{
		return $this->getLoadKnowledge() === RelationLoadKnowledge::Unknown;
	}
}
