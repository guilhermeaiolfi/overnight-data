<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Planning\Command;

/** @implements HookPointInterface<Closure(Command, Enrichment|BeforeExecution): (Closure|null|void)> */
enum CommandHook implements HookPointInterface
{
	/** Enriches the mutable Command (fields, conditions, dependencies, returning). */
	case Enrich;

	/** Final verification of the frozen Command immediately before sending it to the adapter. */
	case BeforeExecute;
}
