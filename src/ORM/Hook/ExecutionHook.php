<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\Command;

/** @implements HookPoint<Closure(Outcome, AfterExecution): (Closure|null|void)> */
enum ExecutionHook implements HookPoint
{
	/** Após execução de cada Command; pode agendar trabalho adicional via $after->schedule(). */
	case After;
}
