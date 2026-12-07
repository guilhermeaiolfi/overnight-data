<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\Schema\RelationLoadKnowledge;

final readonly class ToManyRelationChange extends RelationChange
{
	/** @var list<RecordSnapshot> */
	private array $baselineItems;

	/** @var list<RecordSnapshot> */
	private array $added;

	/** @var list<RecordSnapshot> */
	private array $removed;

	/**
	 * @param list<RecordSnapshot> $baselineItems
	 * @param list<RecordSnapshot> $added
	 * @param list<RecordSnapshot> $removed
	 */
	public function __construct(
		RecordSnapshot $owner,
		string $relationName,
		array $baselineItems,
		array $added,
		array $removed,
		RelationLoadKnowledge $loadKnowledge,
	) {
		parent::__construct($owner, $relationName, $loadKnowledge);
		$this->baselineItems = array_values($baselineItems);
		$this->added = array_values($added);
		$this->removed = array_values($removed);
	}

	/**
	 * @return list<RecordSnapshot>
	 */
	public function getBaselineItems(): array
	{
		return $this->baselineItems;
	}

	/**
	 * @return list<RecordSnapshot>
	 */
	public function getAdded(): array
	{
		return $this->added;
	}

	/**
	 * @return list<RecordSnapshot>
	 */
	public function getRemoved(): array
	{
		return $this->removed;
	}

	public function isUnloaded(): bool
	{
		return $this->getLoadKnowledge() === RelationLoadKnowledge::Unknown;
	}

	public function isPartiallyLoaded(): bool
	{
		return $this->getLoadKnowledge() === RelationLoadKnowledge::Partial;
	}

	public function isFullyLoaded(): bool
	{
		return $this->getLoadKnowledge() === RelationLoadKnowledge::Full;
	}
}
