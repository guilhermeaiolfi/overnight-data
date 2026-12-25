<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

/** The presented members come from this relation on the structural target. */
interface RelationResultSourceInterface
{
	public function getResultRelation(): ?RelationInterface;

	/** @return array<string, bool> Fields exposed by this step and their write permissions. */
	public function getExposedFields(): array;

	/** Does the intermediate selection restrict membership beyond the structural keys? */
	public function hasResultFilter(): bool;
}
