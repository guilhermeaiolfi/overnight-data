<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\FlushResult;

/**
 * Optional data-layer validation hook for session writes.
 *
 * Implementations may validate available fields on a transformed {@see FlushPlan}
 * before SQL executes (when early plan validation is requested) and validate final
 * persisted receipts on {@see FlushResult} inside the flush transaction's beforeCommit
 * hook after generated keys and relation foreign keys have resolved.
 */
interface WriteValidatorInterface
{
	public function validatePlan(FlushPlan $plan): void;

	public function validateFlushResult(FlushResult $result): void;
}
