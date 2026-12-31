<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\Command;

/** Single fluent registration contract shared by sessions, collections, and behaviors. */
interface HooksInterface
{
	/**
	 * @template THandler of Closure
	 * @param HookPointInterface<THandler> $point
	 * @param THandler $handler
	 * @phpstan-param ($point is CommandHook
	 *     ? Closure(Command, ($point is CommandHook::Enrich ? Enrichment : BeforeExecution)): (Closure|null|void)
	 *     : ($point is ReportHook::BeforeCommit ? Closure(list<Outcome>, BeforeCommit): (Closure|null|void) : THandler)) $handler
	 */
	public function on(HookPointInterface $point, Closure $handler): static;
}
