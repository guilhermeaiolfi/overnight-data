<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPointInterface<Closure(bool, ?Throwable, list<Outcome>): (Closure|null|void)> */
enum FinishHook implements HookPointInterface
{
	/** End of every attempt (committed?, primary error?, outcomes). */
	case Finished;
}
