<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Schema\RelationLoadKnowledge;

/**
 * In-memory record holder for one loaded row during fetch assembly.
 *
 * Keeps scalar values separate from attached child relations so field names
 * never collide with relation container names and shared targets (e.g. BelongsTo
 * or M2M) can be referenced by multiple parents without PHP `&` references.
 *
 * @phpstan-type ChildValue ResultRecord|ResultOccurrence|list<ResultRecord|ResultOccurrence>|null
 */
final class ResultRecord
{
	/**
	 * @var array<string, ChildValue>
	 */
	public array $children = [];

	/** @var array<string, RelationLoadKnowledge> Per-owner overrides reported by child loaders. */
	public array $coverage = [];

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed>|null $projection Already assembled by the destination's own schema.
	 */
	public function __construct(
		public array $values,
		public readonly ?array $projection = null,
	) {
	}
}
