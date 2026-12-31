<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;

/** @implements HookPointInterface<Closure(bool, FlushStatus): (Closure|null|void)> */
enum FinishHook implements HookPointInterface
{
	/** End of every attempt. The first argument says whether the database committed. */
	case Finished;
}
