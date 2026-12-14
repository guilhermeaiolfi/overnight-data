<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

/**
 * Intermediate collected effect tracked during flush compilation.
 *
 * @internal
 */
final readonly class CollectedEffect
{
	public function __construct(
		public RowEffect $effect,
		public string $origin,
		public int $order,
		public bool $fromRecordNewInsert = false,
		public bool $fromRelation = false,
	) {
	}
}
