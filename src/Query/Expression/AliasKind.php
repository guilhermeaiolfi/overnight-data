<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

/** @internal Only unresolved dotted paths may be routed into a relation. */
enum AliasKind
{
	case Label;
	case Path;
	case Group;
}
