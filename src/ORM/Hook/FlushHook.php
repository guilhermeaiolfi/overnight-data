<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use DateTimeImmutable;

/** @implements HookPoint<Closure(DateTimeImmutable): (Closure|null|void)> */
enum FlushHook implements HookPoint
{
	/** Início de flush(), mesmo vazio (uma vez por tentativa). */
	case Before;
}
