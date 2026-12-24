<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use function array_keys;
use function array_values;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use function ON\Data\ORM\Relation\m2mColumnMaps;
use function ON\Data\ORM\Relation\readScalarTuple;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use RuntimeException;

final readonly class ManyToManyLoader implements RelationLoaderInterface
{
	public function navigate(RelationInterface $relation, mixed $ownerRow, RowIndexInterface $index): array
	{
		if (! $relation instanceof M2MRelation) {
			throw new RuntimeException('ManyToManyLoader requires M2MRelation.');
		}

		$toTarget = $relation->getThrough()->resolveSchema();
		['through' => $through, 'ownerKey' => $ownerKey, 'targetKey' => $targetKey] = m2mColumnMaps(
			$relation->resolveSchema(),
			$toTarget,
		);
		$targetCol = $toTarget->target;

		$ownerTuple = readScalarTuple($ownerRow, array_values($ownerKey), $index);
		if ($ownerTuple === null) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}

		$ownerPivotCols = array_keys($ownerKey);
		$targetPivotCols = array_keys($targetKey);
		$targetCols = array_values($targetKey);

		$members = [];
		$allResolved = true;
		foreach ($index->findBy($through, $ownerPivotCols, $ownerTuple) as $pivot) {
			$targetTuple = readScalarTuple($pivot, $targetPivotCols, $index);
			$target = $targetTuple !== null
				? $index->findUnique($targetCol, $targetCols, $targetTuple)
				: null;
			if ($target === null) {
				$allResolved = false;

				continue;
			}
			$members[] = $target;
		}

		$sliceCoverage = $index->coverage($through, $ownerPivotCols, $ownerTuple);
		$coverage = match (true) {
			$sliceCoverage === RelationCoverage::Full && $allResolved => RelationCoverage::Full,
			! $allResolved || $members !== [] || $sliceCoverage === RelationCoverage::Partial => RelationCoverage::Partial,
			default => RelationCoverage::Unknown,
		};

		return ['members' => $members, 'coverage' => $coverage];
	}
}
