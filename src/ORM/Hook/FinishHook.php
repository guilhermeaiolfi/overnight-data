<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPoint<Closure(bool, ?Throwable, list<Outcome>): (Closure|null|void)> */
enum FinishHook implements HookPoint
{
	/** Encerramento de toda tentativa (committed?, erro principal?, resultados). */
	case Finished;
}
