<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPoint<Closure(Throwable, string, list<Outcome>): (Closure|null|void)> */
enum FailureHook implements HookPoint
{
	/** Quando a tentativa falha (recebe causa principal, etapa e resultados provisórios). */
	case Failed;
}
