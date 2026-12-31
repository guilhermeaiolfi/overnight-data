<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Write\RelationMutationInterface;

/** Stateless ORM-layer Planner contract: ONLY plan() over local mutation. */
interface RelationPlannerInterface
{
	public function plan(
		RelationInterface $relation,
		RelationMutationInterface $mutation,
		Planning $planning,
	): void;
}
