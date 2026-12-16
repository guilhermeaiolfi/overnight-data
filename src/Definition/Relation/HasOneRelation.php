<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\Query\Relation\Loader\HasOneLoader;

class HasOneRelation extends AbstractRelation
{
	protected ?string $loader = HasOneLoader::class;

	protected ?string $persistencePlanner = HasOnePersistencePlanner::class;

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		parent::validateForBuild($context);
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->requireCollectionOwner(static::class)->getName();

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

	protected function initialize(): void
	{
		$this->requireCollectionOwner(static::class);
	}
}
