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
	/**
	 * @param array<string, mixed> $tupleGuardFields
	 */
	public function __construct(
		public RowEffect $effect,
		public string $origin,
		public int $order,
		public bool $fromRecordNewInsert = false,
		public bool $evictOnZeroRows = false,
		public array $tupleGuardFields = [],
	) {
	}

	/**
	 * @param array<string, mixed> $tupleGuardFields
	 */
	public function withBinding(RowEffect $effect, bool $evictOnZeroRows, array $tupleGuardFields): self
	{
		return new self(
			$effect,
			$this->origin,
			$this->order,
			false,
			$evictOnZeroRows,
			$tupleGuardFields,
		);
	}
}
