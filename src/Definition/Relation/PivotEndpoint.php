<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;

/** @internal Structural link contributed by M2M. Its declaration owns DDL and tenant references. */
final class PivotEndpoint extends BelongsToRelation
{
	public static function forExplicitCollection(Collection $pivot, M2MThrough $through): self
	{
		$relation = $through->end();

		return new self($pivot, $relation->getName(), [
			'collectionName' => $relation->getCollectionName(),
			'inner_keys' => $through->getOuterKeys(),
			'outer_keys' => $relation->getOuterKeys(),
			'nullable' => false,
			'foreign_key' => false,
		]);
	}

	public function generate(DefinitionBuildContext $context): void
	{
		if ($this->requireCollectionParent(static::class)->isGenerated()) {
			$this->generateKeyFields($context);
		}
	}

	public function getForeignKeySpecs(): array
	{
		return [];
	}
}
