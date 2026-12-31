<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use Throwable;

/** @implements HookPointInterface<Closure(Throwable, FlushStatus): (Closure|null|void)> */
enum FailureHook implements HookPointInterface
{
	/** The primary error and the status of the failed attempt. */
	case Failed;
}
