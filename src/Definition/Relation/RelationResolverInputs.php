<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

/** Additional source fields needed to resolve a row-dependent link. */
interface RelationResolverInputs
{
	/** @return list<string> */
	public function getResolverFields(): array;
}
