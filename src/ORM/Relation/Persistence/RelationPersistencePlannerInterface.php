<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;

interface RelationPersistencePlannerInterface
{
	public function validateTarget(RelationInterface $relation, RecordState $target): void;

	public function validateState(RelationInterface $relation, RelationStateInterface $state): void;

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void;

	public function onCommand(
		CommandInterface $command,
		RecordState $record,
		RelationInterface $relation,
		RelationStateInterface $change,
	): void;
}
