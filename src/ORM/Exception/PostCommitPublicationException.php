<?php

declare(strict_types=1);

namespace ON\Data\ORM\Exception;

use ON\Data\ORM\Persistence\FlushResult;
use Throwable;

final class PostCommitPublicationException extends PersistenceException
{
	public function __construct(public readonly FlushResult $result, Throwable $previous)
	{
		parent::__construct('The flush committed, but publishing its result to the session failed.', 0, $previous);
	}
}
