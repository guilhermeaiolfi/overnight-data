<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordState;

/**
 * Membership diff for a single relation produced by {@see RelationEditor::diff()}.
 */
final readonly class RelationDiff
{
	/**
	 * @param list<RecordState> $added
	 * @param list<RecordState> $removed
	 * @param list<RecordState> $current
	 * @param list<RecordState> $baseline
	 */
	public function __construct(
		public RecordState $owner,
		public string $relationName,
		public array $added = [],
		public array $removed = [],
		public array $current = [],
		public array $baseline = [],
		private ?bool $changed = null,
	) {
	}

	public function hasChanges(): bool
	{
		return $this->changed ?? ($this->added !== [] || $this->removed !== []);
	}
}
