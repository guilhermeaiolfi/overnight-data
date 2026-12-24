<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use function array_keys;
use function array_values;
use function in_array;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use function ON\Data\ORM\Relation\foreignKeyColumnMap;
use function ON\Data\ORM\Relation\readScalarTuple;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use RuntimeException;

final readonly class BelongsToLoader implements RelationLoaderInterface
{
	public function navigate(RelationInterface $relation, mixed $ownerRow, RowIndexInterface $index): array
	{
		if (! $relation instanceof BelongsToRelation) {
			throw new RuntimeException('BelongsToLoader requires BelongsToRelation.');
		}

		$fk = foreignKeyColumnMap($relation, onOwner: true);
		$vals = $index->read($ownerRow, array_keys($fk));
		if ($vals === null) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}
		if (in_array(null, $vals, true)) {
			return ['members' => [], 'coverage' => RelationCoverage::Full];
		}

		$tuple = readScalarTuple($ownerRow, array_keys($fk), $index);
		if ($tuple === null) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}

		$target = $index->findUnique($relation->getCollection(), array_values($fk), $tuple);

		return $target !== null
			? ['members' => [$target], 'coverage' => RelationCoverage::Full]
			: ['members' => [], 'coverage' => RelationCoverage::Partial];
	}
}
