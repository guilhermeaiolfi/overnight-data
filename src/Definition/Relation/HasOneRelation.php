<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\Query\Relation\Loader\HasOneLoader;
use ON\Data\Support\DefinitionNode;

/**
 * Has-one relation definition.
 */
class HasOneRelation extends AbstractRelation implements RequiresEmptyTarget
{
	/**
	 * @param array<string, mixed> $values
	 * @param array<string, array<string, mixed>> $rawChildren
	 * @param array<string, array<string, mixed>> $rawPlugins
	 * @param array<string, mixed> $extraState
	 */
	protected function __construct(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		array $values = [],
		array $rawChildren = [],
		array $rawPlugins = [],
		array $extraState = [],
	) {
		parent::__construct($owner, $name, $values, $rawChildren, $rawPlugins, $extraState);
		$this->requireCollectionParent(static::class);
	}

	protected static function defaultLoader(): ?string
	{
		return HasOneLoader::class;
	}

	protected static function defaultPersistencePlanner(): ?string
	{
		return HasOnePersistencePlanner::class;
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		parent::validate($context);
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->requireCollectionParent(static::class)->getName();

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
