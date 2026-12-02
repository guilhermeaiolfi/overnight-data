<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Persistence\PersistenceContext;

interface PersistencePlanRuleInterface
{
	/** Validate the resulting record state and queued commands without mutating them. */
	public function validate(PersistenceContext $context): void;
}
