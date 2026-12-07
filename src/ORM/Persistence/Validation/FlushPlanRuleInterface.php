<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Persistence\FlushPlan;

interface FlushPlanRuleInterface
{
	/** Validate a compiled flush plan before execution. */
	public function validate(FlushPlan $plan): void;
}
