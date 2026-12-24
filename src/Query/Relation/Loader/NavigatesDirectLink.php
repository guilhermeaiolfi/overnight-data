<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Schema\RelationLoadKnowledge;

trait NavigatesDirectLink
{
	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $index): array
	{
		if (! $relation instanceof FixedTargetRelationInterface || ! $relation instanceof RelationSchemaResolverInterface || $relation->isDynamic()
			|| $relation->getWhere() !== [] || $relation->getOrderBy() !== []) {
			return ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
		}
		$link = $relation->resolveSchema();
		if ($link->cardinality !== $relation->getCardinality() || $link->target !== $relation->getCollection()) {
			return ['members' => [], 'coverage' => RelationLoadKnowledge::Unknown];
		}

		return $index->follow($owner, $link);
	}
}
