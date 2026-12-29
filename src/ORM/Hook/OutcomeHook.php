<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPointInterface<Closure(Throwable, list<Outcome>): (Closure|null|void)> */
enum OutcomeHook implements HookPointInterface
{
	/** After a confirmed rollback. */
	case RolledBack;

	/** When the transaction outcome is indeterminate. */
	case Indeterminate;
}
