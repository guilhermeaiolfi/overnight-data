<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use LogicException;

final class RelationTarget
{
	public static function requireFixed(RelationInterface $relation): FixedTargetRelationInterface
	{
		if (! $relation instanceof FixedTargetRelationInterface) {
			throw new LogicException("Relation '{$relation->getName()}' requires a source row to resolve its target.");
		}

		return $relation;
	}
}
