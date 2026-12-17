<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Relation\Persistence\BelongsToPersistencePlanner;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only runtime belongs-to relation definition.
 */
class BelongsToRelation extends AbstractRelation
{
	protected bool $nullable = true;

	protected ?string $loader = BelongsToLoader::class;

	protected ?string $persistencePlanner = BelongsToPersistencePlanner::class;

	/**
	 * @param array<string, mixed> $state
	 */
	final protected function __construct(Definitions|Registry|DefinitionNode $owner, string $name, array $state = [])
	{
		parent::__construct($owner, $name, $state);
		$this->requireCollectionOwner(static::class);
	}

	public function getForeignKeySpecs(): array
	{
		$parent = $this->requireCollectionOwner(static::class)->getName();

		return [
			new ForeignKeySpec(
				owningCollection: $parent,
				owningFields: $this->getInnerKeys(),
				referencedCollection: $this->getCollectionName(),
				referencedFields: $this->getOuterKeys(),
				sourceLabel: $parent . '.' . $this->getName(),
				enabled: $this->hasForeignKey(),
				onDelete: $this->getExplicitOnDelete(),
				onUpdate: $this->getExplicitOnUpdate(),
			),
		];
	}
}
