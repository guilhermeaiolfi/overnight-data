<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** @implements HookPointInterface<Closure(Throwable, string, list<Outcome>): (Closure|null|void)> */
enum FailureHook implements HookPointInterface
{
	/** Quando a tentativa falha (recebe causa principal, etapa e resultados provisórios). */
	case Failed;
}
