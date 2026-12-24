<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use function ON\Data\ORM\Relation\navigateInverseForeignKey;
use RuntimeException;

final readonly class HasOneLoader implements RelationLoaderInterface
{
	public function navigate(RelationInterface $relation, mixed $ownerRow, RowIndexInterface $index): array
	{
		if (! $relation instanceof HasOneRelation) {
			throw new RuntimeException('HasOneLoader requires HasOneRelation.');
		}

		return navigateInverseForeignKey($relation, $ownerRow, $index);
	}
}
