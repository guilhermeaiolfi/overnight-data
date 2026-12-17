<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring has-many relation. Builds into read-only {@see HasManyRelation}.
 */
class MutableHasManyRelation extends HasManyRelation implements MutableDefinitionInterface, BuildableRelationInterface
{
	use MutableRelationTrait;

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		$this->validateBaseRelationForBuild($context);
	}

	protected function defaultRuntimeClass(): string
	{
		return HasManyRelation::class;
	}
}
