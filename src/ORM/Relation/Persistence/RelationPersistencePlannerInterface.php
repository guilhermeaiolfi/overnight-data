<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;

interface RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void;

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable;
}
