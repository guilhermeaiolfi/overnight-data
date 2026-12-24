<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Write\ChangeSet;

/** @implements HookPoint<Closure(list<ChangeSet>): (Closure|null|void)> */
enum SyncHook implements HookPoint
{
	/** Após sincronizar/congelar ChangeSets, antes do planejamento (uma vez por tentativa e por coleção participante). */
	case After;
}
