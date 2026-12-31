<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use DateTimeImmutable;
use ON\Data\Hook\HookScope;

/** @implements HookPointInterface<Closure(DateTimeImmutable, HookScope): (Closure|null|void)> */
enum FlushHook implements HookPointInterface
{
	/** Start of flush(), even when empty (once per attempt). */
	case Before;
}
