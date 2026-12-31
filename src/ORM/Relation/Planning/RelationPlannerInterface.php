<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\Planning;

/** Stateless ORM-layer Planner contract: ONLY plan() over local mutation. */
interface RelationPlannerInterface
{
	public function plan(
		RelationInterface $relation,
		RelationMutation $mutation,
		Planning $planning,
	): void;
}
