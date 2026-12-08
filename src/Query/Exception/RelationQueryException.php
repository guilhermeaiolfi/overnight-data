<?php

declare(strict_types=1);

namespace ON\Data\Query\Exception;

use InvalidArgumentException;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;

final class RelationQueryException extends InvalidArgumentException
{
	public static function foreignRelation(RelationRef $relation, SelectQuery $query): self
	{
		return new self(sprintf(
			'Relation "%s" belongs to a different query than the one calling relatedQuery() on source "%s".',
			implode('.', $relation->getPath()),
			$query->getSourceName(),
		));
	}

	public static function firstOfManyUnsupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'relatedQuery() does not support first-of-many relation "%s" until ordered predicate semantics are defined.',
			implode('.', $relation->getPath()),
		));
	}
}
