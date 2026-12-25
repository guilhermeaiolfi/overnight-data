<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Field\FieldInterface;

/** The presented members come from this relation on the structural target. */
interface RelationResultSourceInterface
{
	public function getResultRelation(): ?RelationInterface;

	/** @return array{field: FieldInterface, writable: bool}|null */
	public function resolveExposedField(string $name): ?array;

	/** Does the intermediate selection restrict membership beyond the structural keys? */
	public function hasResultFilter(): bool;
}
