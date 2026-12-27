<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\RelationLoadKnowledge;

/** Optional loader behavior for relations that cannot be followed by keys alone. */
interface RecordNavigatorInterface
{
	/** @return array{members: list<Record>, coverage: RelationLoadKnowledge} */
	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $records): array;
}
