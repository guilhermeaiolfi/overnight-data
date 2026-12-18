<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence\Internal;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushCompiler;

/**
 * A merged command must satisfy every contributor's affected-row expectation.
 * @internal
 * @phpstan-import-type CollectedWrite from FlushCompiler
 */
final class MergeAffectedRows
{
	/** @param list<CollectedWrite> $items */
	public static function resolve(array $items, CollectionInterface $collection, string $rowLabel): ExpectedAffectedRows
	{
		$expected = $items[0]['effect']->expectedAffectedRows;
		foreach (array_slice($items, 1) as $item) {
			$mergedExpected = $expected->intersect($item['effect']->expectedAffectedRows);
			if ($mergedExpected === null) {
				throw new StateException(sprintf(
					"Conflicting expected affected-row counts on collection '%s' row '%s' between %s (%s) and %s (%s).",
					$collection->getName(),
					$rowLabel,
					$items[0]['origin'],
					$expected->describe(),
					$item['origin'],
					$item['effect']->expectedAffectedRows->describe(),
				));
			}
			$expected = $mergedExpected;
		}

		if ($expected->accepts(0) && count($items) > 1) {
			$first = $items[0];
			$firstConditions = $first['effect']->conditions;
			foreach (array_slice($items, 1) as $other) {
				if ($firstConditions !== $other['effect']->conditions) {
					throw new StateException(sprintf(
						"Conflicting conditional writes on collection '%s' row '%s': cannot merge independently guarded optional effects from %s and %s.",
						$collection->getName(),
						$rowLabel,
						$first['origin'],
						$other['origin'],
					));
				}
			}
		}

		return $expected;
	}
}
