<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;

/**
 * Has-one relation definition.
 */
class HasOneRelation extends AbstractRelation implements RequiresEmptyTargetInterface, RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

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

	public function foreignKeyOnOwner(): bool
	{
		return false;
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		parent::validate($context);
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$this->getCollection(),
			$this->getKeyPairing(),
			RelationCardinality::SINGLE,
			ReferenceSide::TARGET,
		);
	}

	public function getForeignKeySpecs(): array
	{
		return [ForeignKeySpec::fromSchema($this->resolveSchema(), $this)];
	}
}
