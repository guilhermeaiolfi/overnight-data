<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring first-of-many relation. Builds into read-only {@see FirstOfManyRelation}.
 */
class MutableFirstOfManyRelation extends FirstOfManyRelation implements MutableDefinitionInterface, BuildableRelationInterface
{
	use MutableRelationTrait;

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		$this->validateBaseRelationForBuild($context);
	}

	protected function defaultRuntimeClass(): string
	{
		return FirstOfManyRelation::class;
	}
}
