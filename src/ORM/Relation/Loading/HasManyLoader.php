<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Loading;

use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\RelationInterface;
use function ON\Data\ORM\Relation\navigateInverseForeignKey;
use RuntimeException;

final readonly class HasManyLoader implements RelationLoaderInterface
{
	public function navigate(RelationInterface $relation, mixed $ownerRow, RowIndexInterface $index): array
	{
		if (! $relation instanceof HasManyRelation) {
			throw new RuntimeException('HasManyLoader requires HasManyRelation.');
		}

		return navigateInverseForeignKey($relation, $ownerRow, $index);
	}
}
