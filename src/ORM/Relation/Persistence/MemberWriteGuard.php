<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Record\RecordSnapshot;

/** Constrain an existing member write to the relationship observed at load time. */
interface MemberWriteGuard
{
	public function guardMemberWrite(RowEffect $effect, RelationInterface $relation, RecordSnapshot $owner): RowEffect;
}
