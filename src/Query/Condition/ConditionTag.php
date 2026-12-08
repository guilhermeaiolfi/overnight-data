<?php

declare(strict_types=1);

namespace ON\Data\Query\Condition;

use ON\Data\Query\SelectQuery;

enum ConditionTag: string
{
	/** Caller {@see SelectQuery::where()}. */
	case USER = 'user';

	/** Separate-query parent-key IN / OR correlation (chunk-replaced). */
	case CORRELATION = 'correlation';

	/** Temporary primary-key predicate for {@see SelectQuery::fetchOne()} identity sugar. */
	case IDENTITY = 'identity';
}
