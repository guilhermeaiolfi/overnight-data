<?php

declare(strict_types=1);

namespace ON\Data\Record;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;

/** @internal Read-only query backend for {@see RecordQuery}. */
final readonly class RecordQuerySource
{
	/**
	 * @param Closure(CollectionInterface, array<string, mixed>): array{0: list<Record>, 1: array<string, mixed>} $resolve
	 * @param Closure(CollectionInterface, array<string, mixed>): ?Record $matchUnique
	 * @param Closure(CollectionInterface): int $count
	 * @param Closure(CollectionInterface, list<string>, list<int|string>): RelationCoverage $coverage
	 */
	public function __construct(
		public Closure $resolve,
		public Closure $matchUnique,
		public Closure $count,
		public Closure $coverage,
	) {
	}
}
