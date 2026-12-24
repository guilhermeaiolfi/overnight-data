<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

/**
 * Read-only derived view of a has-many association: one ordered child per parent.
 *
 * Mutations belong on the underlying has-many association or child collection.
 */
class FirstOfManyRelation extends HasManyRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}

	public function getForeignKeySpecs(): array
	{
		return [];
	}
}
