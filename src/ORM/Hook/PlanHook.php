<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Write\ChangeSet;

/** @implements HookPointInterface<Closure(ChangeSet, Planning): (Closure|null|void)> */
enum PlanHook implements HookPointInterface
{
	/** Planejamento lógico de cada ChangeSet (ex.: SoftDeletes traduz Delete -> Update). */
	case Plan;
}
