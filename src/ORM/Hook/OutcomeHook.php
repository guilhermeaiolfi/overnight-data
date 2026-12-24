<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPoint<Closure(Throwable, list<Outcome>): (Closure|null|void)> */
enum OutcomeHook implements HookPoint
{
	/** Após rollback confirmado. */
	case RolledBack;

	/** Quando o desfecho da transação for desconhecido. */
	case Indeterminate;
}
