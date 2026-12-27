<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use RuntimeException;
use Throwable;

/** The database confirmed the commit. Never replay the failed batch. */
final class PostCommitException extends RuntimeException
{
	public function __construct(Throwable $cause, public readonly bool $reconciled)
	{
		parent::__construct(
			$reconciled
				? 'Database commit confirmed. Reconciliation completed but a post-commit hook failed.'
				: 'Database commit confirmed. Reconciliation failed. Open a new session. ' . $cause->getMessage(),
			previous: $cause,
		);
	}
}
