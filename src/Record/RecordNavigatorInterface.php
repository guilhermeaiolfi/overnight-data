<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Definition\Relation\RelationInterface;

/** Optional loader behavior for relations that cannot be followed by keys alone. */
interface RecordNavigatorInterface
{
	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function navigate(RelationInterface $relation, Record $owner, RecordIndexInterface $records): array;
}
