<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Internal;

use ON\Data\ORM\Persistence\FlushCompiler;
use ON\Data\ORM\Relation\RelationChange;

/**
 * Keep every contributing path even when several planners update the same row.
 * @internal
 * @phpstan-import-type CollectedWrite from FlushCompiler
 */
final class MergeRelationOrigins
{
	/**
	 * @param list<CollectedWrite> $items
	 * @return list<RelationChange>
	 */
	public static function collect(array $items): array
	{
		$changes = [];
		foreach ($items as $item) {
			$change = $item['relationChange'];
			if ($change !== null) {
				$changes[spl_object_id($change)] = $change;
			}
		}

		return array_values($changes);
	}
}
