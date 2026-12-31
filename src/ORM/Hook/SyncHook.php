<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Hook\HookScope;
use ON\Data\ORM\Write\ChangeSet;

/** @implements HookPointInterface<Closure(list<ChangeSet>, HookScope): (Closure|null|void)> */
enum SyncHook implements HookPointInterface
{
	/** After synchronizing/freezing ChangeSets, before planning (once per attempt and participating collection). */
	case After;
}
