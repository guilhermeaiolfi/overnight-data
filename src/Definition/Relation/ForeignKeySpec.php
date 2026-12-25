<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

final readonly class ForeignKeySpec
{
	/**
	 * @param list<string> $owningFields
	 * @param list<string> $referencedFields
	 */
	public function __construct(
		public string $owningCollection,
		public array $owningFields,
		public string $referencedCollection,
		public array $referencedFields,
		public string $sourceLabel,
		public bool $enabled = true,
		public ?ForeignKeyAction $onDelete = null,
		public ?ForeignKeyAction $onUpdate = null,
	) {
	}

	public static function fromSchema(RelationSchema $schema, RelationInterface $relation): self
	{
		$onSource = $schema->referenceSide === ReferenceSide::SOURCE;
		$keys = $onSource ? $schema->keys : $schema->keys->reverse();

		return new self(
			owningCollection: ($onSource ? $schema->source : $schema->target)->getName(),
			owningFields: $keys->getLeftFields(),
			referencedCollection: ($onSource ? $schema->target : $schema->source)->getName(),
			referencedFields: $keys->getRightFields(),
			sourceLabel: $relation->getParent()->getName() . '.' . $relation->getName(),
			enabled: $relation->hasForeignKey(),
			onDelete: $relation->getExplicitOnDelete(),
			onUpdate: $relation->getExplicitOnUpdate(),
		);
	}
}
