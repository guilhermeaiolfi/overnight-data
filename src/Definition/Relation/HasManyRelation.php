<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;

/**
 * Has-many relation definition.
 */
class HasManyRelation extends AbstractRelation
{
	public function foreignKeyOnOwner(): bool
	{
		return false;
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		parent::validate($context);
	}

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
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
