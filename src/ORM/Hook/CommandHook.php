<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Planning\Command;

/** @implements HookPoint<Closure(Command, Enrichment|BeforeExecution): (Closure|null|void)> */
enum CommandHook implements HookPoint
{
	/** Enriquecimento do Command mutável (campos, condições, dependências, returning). */
	case Enrich;

	/** Verificação final do Command congelado imediatamente antes do envio ao adaptador. */
	case BeforeExecute;
}
