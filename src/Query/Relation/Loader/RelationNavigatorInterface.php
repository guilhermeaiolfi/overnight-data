<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Schema\RelationLoadKnowledge;

/** Optional loader capability. Navigation must never issue a query. */
interface RelationNavigatorInterface
{
	/** @return array{members: list<Record>, coverage: RelationLoadKnowledge} */
	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $index): array;
}
