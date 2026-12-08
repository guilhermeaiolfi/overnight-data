<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

/** Storage values returned by a single-row INSERT. */
final readonly class InsertResult
{
	/**
	 * @param non-negative-int $affectedRows
	 * @param array<string, mixed>|null $row Returned columns keyed by SQL column name.
	 */
	public function __construct(
		public int $affectedRows,
		public ?array $row = null,
		public ?string $insertId = null,
	) {
	}
}
