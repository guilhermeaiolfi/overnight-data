<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Validation;

use ON\Data\ORM\Persistence\RelationEffects;
use ON\Data\ORM\Record\RecordStateStore;

interface PersistencePlanRuleInterface
{
	/** Validate the proposed effects and current record state without mutating either. */
	public function validate(RelationEffects $effects, RecordStateStore $records): void;
}
