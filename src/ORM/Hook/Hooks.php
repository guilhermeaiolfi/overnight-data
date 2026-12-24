<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Planning\Command;

/** Contrato fluente único de registro em sessão, coleção e behaviors. */
interface Hooks
{
	/**
	 * @template THandler of Closure
	 * @param HookPoint<THandler> $point
	 * @param THandler $handler
	 * @phpstan-param ($point is CommandHook ? Closure(Command, ($point is CommandHook::Enrich ? Enrichment : BeforeExecution)): (Closure|null|void) : THandler) $handler
	 */
	public function on(HookPoint $point, Closure $handler): static;
}
