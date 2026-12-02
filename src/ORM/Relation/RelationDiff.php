<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Record\RecordState;

final readonly class RelationDiff
{
	/**
	 * @param list<RecordState> $added
	 * @param list<RecordState> $removed
	 */
	public function __construct(
		private array $added = [],
		private array $removed = [],
		private bool $cleared = false,
	) {
	}

	public static function empty(): self
	{
		return new self();
	}

	/** @return list<RecordState> */
	public function getAdded(): array
	{
		return $this->added;
	}

	/** @return list<RecordState> */
	public function getRemoved(): array
	{
		return $this->removed;
	}

	public function isCleared(): bool
	{
		return $this->cleared;
	}

	public function hasChanges(): bool
	{
		return $this->cleared || $this->added !== [] || $this->removed !== [];
	}

	public function isEmpty(): bool
	{
		return ! $this->hasChanges();
	}
}
