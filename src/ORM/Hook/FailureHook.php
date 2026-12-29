<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPointInterface<Closure(Throwable, string, list<Outcome>): (Closure|null|void)> */
enum FailureHook implements HookPointInterface
{
	/** When the attempt fails (receives primary cause, stage, and provisional outcomes). */
	case Failed;
}
