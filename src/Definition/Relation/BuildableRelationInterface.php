<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;

/**
 * Optional relation hooks that {@see Definitions::build()} runs on a detached working copy.
 */
interface BuildableRelationInterface
{
	/**
	 * Add missing fields required by this relation. Leave existing fields unchanged.
	 *
	 * Generation repeats until the total field count stabilizes. Implementations must
	 * be idempotent. Use {@see Definitions::beforeGenerate()} or
	 * {@see Definitions::afterGenerate()} for other schema changes.
	 */
	public function generate(DefinitionBuildContext $context): void;

	/**
	 * Check the relation's structure and field compatibility after {@see Definitions::afterGenerate()}.
	 */
	public function validate(DefinitionBuildContext $context): void;
}
