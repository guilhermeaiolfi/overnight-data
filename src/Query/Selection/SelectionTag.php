<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

enum SelectionTag: string
{
	/** Auto-added default star selection cleared on explicit select(). */
	case DEFAULT = 'on.default';

	/** Caller {@see SelectQuery::select()}. */
	case USER = 'on.user';

	/** Internal selections added by loaders or query machinery. */
	case INTERNAL = 'on.internal';
}
