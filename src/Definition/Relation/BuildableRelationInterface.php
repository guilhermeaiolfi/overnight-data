<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;

/**
 * Optional polymorphic build participation contract for relation definitions.
 *
 * Executed during {@see Definitions::build()} on a detached
 * working graph in two deterministic phases:
 *  1. {@see prepareForBuild()} — generate derived definitions (e.g. missing local FK fields).
 *  2. {@see validateForBuild()} — validate cross-collection structure and field compatibility.
 */
interface BuildableRelationInterface
{
	public function prepareForBuild(DefinitionBuildContext $context): void;

	public function validateForBuild(DefinitionBuildContext $context): void;
}
