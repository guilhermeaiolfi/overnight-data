<?php

declare(strict_types=1);

namespace ON\Data\Query\Condition;

use ON\Data\Query\SelectQuery;

enum ConditionTag: string
{
	/** Caller {@see SelectQuery::where()}. */
	case USER = 'on.user';

	/** Toggleable application/definition scopes (e.g. soft delete, published). */
	case SCOPE = 'scope';

	/** Security / tenant / authorization policies. */
	case POLICY = 'policy';

	/** Separate-query parent-key IN / OR correlation (chunk-replaced). */
	case CORRELATION = 'on.correlation';

	/** Temporary primary-key predicate for {@see SelectQuery::fetchOne()} identity sugar. */
	case IDENTITY = 'on.identity';
}
