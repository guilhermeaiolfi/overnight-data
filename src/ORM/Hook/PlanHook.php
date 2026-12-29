<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Write\ChangeSet;

/** @implements HookPointInterface<Closure(ChangeSet, Planning): (Closure|null|void)> */
enum PlanHook implements HookPointInterface
{
	/** Logical planning for each ChangeSet (e.g. SoftDeletes translates Delete -> Update). */
	case Plan;
}
