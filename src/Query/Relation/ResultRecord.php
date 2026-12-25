<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Record\ReadBatch;

/**
 * In-memory record holder for one loaded row during fetch assembly.
 *
 * Keeps scalar values separate from attached child relations so field names
 * never collide with relation container names and shared targets (e.g. BelongsTo
 * or M2M) can be referenced by multiple parents without PHP `&` references.
 *
 * @phpstan-type ChildValue ResultRecord|ResultOccurrence|list<ResultRecord|ResultOccurrence>|null
 */
final readonly class ResultRecord
{
	public function __construct(
		private array $values,
		public ?array $projection = null,
		private ?ReadBatch $batch = null,
		private int $slot = 0,
	) {
	}

	/** @return array<string, mixed> */
	public function values(): array
	{
		return $this->batch === null ? $this->values : $this->batch->fields($this->slot) + $this->values;
	}
}
