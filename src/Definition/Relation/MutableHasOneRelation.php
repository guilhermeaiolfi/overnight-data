<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring has-one relation. Builds into read-only {@see HasOneRelation}.
 */
class MutableHasOneRelation extends HasOneRelation implements MutableDefinitionInterface, BuildableRelationInterface
{
	use MutableRelationTrait;

	public function validateForBuild(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		$this->validateBaseRelationForBuild($context);
	}

	protected function defaultRuntimeClass(): string
	{
		return HasOneRelation::class;
	}
}
