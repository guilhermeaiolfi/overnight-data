<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Build\DefinitionBuildContext;

/** Contribute collections and their links on the detached graph before field generation. */
interface CollectionContributorInterface
{
	public function contributeCollections(DefinitionBuildContext $context): void;
}
