<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Relation\Planning\RelationMutation;

/** @implements HookPointInterface<Closure(RelationMutation, RelationObservation): (Closure|null|void)> */
enum RelationHook implements HookPointInterface
{
	/** Once per mutation and resulting command, scoped to the relation owner. */
	case Planned;
}
