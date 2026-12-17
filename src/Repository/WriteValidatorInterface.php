<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;

/**
 * Optional data-layer validation hook for repository writes.
 *
 * Implementations may validate available fields on a transformed {@see FlushDraft}
 * before SQL executes (when early draft validation is requested) and validate final
 * persisted receipts on {@see FlushResult} inside the flush transaction's beforeCommit
 * hook after generated keys and relation foreign keys have resolved.
 */
interface WriteValidatorInterface
{
	public function validateDraft(FlushDraft $draft): void;

	public function validateFlushResult(FlushResult $result): void;
}
