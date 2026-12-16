<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\Query\Relation\Loader\HasOneLoader;
use ON\Data\Support\DefinitionNode;

class HasOneRelation extends AbstractRelation
{
	protected ?string $loader = HasOneLoader::class;

	protected ?string $persistencePlanner = HasOnePersistencePlanner::class;

	/**
	 * @param array<string, mixed> $state
	 */
	final protected function __construct(Definitions|Registry|DefinitionNode $owner, string $name, array $state = [])
	{
		parent::__construct($owner, $name, $state);
		$this->requireCollectionOwner(static::class);
	}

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
}
