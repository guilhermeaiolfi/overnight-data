<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

/** Fields selectable from the structural target of this link, before following the result relation. */
interface ExposesRelationFields
{
	/** @return array<string, bool> Logical field name to write permission in the projection. */
	public function getExposedFields(): array;
}
