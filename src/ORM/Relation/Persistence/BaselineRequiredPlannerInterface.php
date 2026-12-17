<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Relation\RelationStateInterface;

/**
 * Capability interface for relation persistence planners that require an authoritative
 * baseline on an existing owner before staging nested target writes.
 */
interface BaselineRequiredPlannerInterface extends RelationPersistencePlannerInterface
{
	public function requiresBaselineForExistingOwner(RelationInterface $relation): bool;

	/**
	 * Validate that an existing owner's prepared relation baseline allows creating
	 * a new nested target (rejecting occupied or unknown baselines as required).
	 */
	public function assertBaselineAllowsCreate(
		RelationInterface $relation,
		?RelationStateInterface $state,
	): void;
}
