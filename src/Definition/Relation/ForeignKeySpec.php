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
}
