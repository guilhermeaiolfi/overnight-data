<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;

/**
 * Has-many relation definition.
 */
class HasManyRelation extends AbstractRelation implements RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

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

	protected function createSchema(array $sourceValues): RelationSchema
	{
		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$this->getCollection(),
			$this->getKeyPairing(),
			RelationCardinality::MANY,
			ReferenceSide::TARGET,
		);
	}

	public function getForeignKeySpecs(): array
	{
		return [ForeignKeySpec::fromSchema($this->resolveSchema(), $this)];
	}
}
