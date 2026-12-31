<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Record\Record;
use Throwable;

final class Enrichment extends HookScope
{
	/** Retry while any handler can still make progress. Fail only on a confirmed stall. */
	public function retry(Closure $handler, Throwable $reason): Closure
	{
		$this->active()->onStall($reason);

		return $handler;
	}

	public function isCreating(Record $record): bool
	{
		return $this->active()->hasPendingCreate($record);
	}
}
