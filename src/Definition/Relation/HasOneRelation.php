<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\Query\Relation\Loader\HasOneLoader;

class HasOneRelation extends AbstractRelation
{
	protected static function definitionDefaults(): array
	{
		return array_replace(parent::definitionDefaults(), [
			'loader' => HasOneLoader::class,
			'persistencePlanner' => HasOnePersistencePlanner::class,
		]);
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->getParent()->getName();

		return [
			new ForeignKeySpec(
				owningCollection: $this->getCollectionName(),
				owningFields: $this->getOuterKeys(),
				referencedCollection: $parent,
				referencedFields: $this->getInnerKeys(),
				sourceLabel: $parent . '.' . $this->getName(),
				enabled: $this->hasForeignKey(),
				onDelete: $this->getExplicitOnDelete(),
				onUpdate: $this->getExplicitOnUpdate(),
			),
		];
	}

	protected function initializeRuntimeState(): void
	{
		parent::initializeRuntimeState();
		$this->requireCollectionParent(static::class);
	}
}
