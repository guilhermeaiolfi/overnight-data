<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordState;

/** Identity used for relation membership and pending changes. */
final class RelationMemberIdentity
{
	public static function key(RecordState $record): string
	{
		$key = $record->getKey();

		return $key === null
			? 'r:' . spl_object_id($record)
			: 'k:' . $record->getCollection()->getName() . ':' . $key->getHash();
	}

	public static function same(?RecordState $left, ?RecordState $right): bool
	{
		return $left === $right
			|| ($left !== null && $right !== null && self::key($left) === self::key($right));
	}
}
