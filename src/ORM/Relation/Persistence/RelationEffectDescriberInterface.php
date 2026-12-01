<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\SessionContext;

interface RelationEffectDescriberInterface extends RelationPersistencePlannerInterface
{
	public function describeEffects(
		SessionContext $context,
		RelationInterface $relation,
		RelationStateInterface $change,
	): RelationPlannedEffects;
}
