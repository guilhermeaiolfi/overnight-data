<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Key;

/**
 * Immutable snapshot of a Record's shared confirmed state (fields, key and deletion flag).
 *
 * Replacing this reference atomically publishes a validated candidate; reinstalling a
 * retained reference restores the Record in O(1) without closures or array copying.
 *
 * @internal
 */
final readonly class SharedState
{
	/**
	 * @param array<string, mixed> $fields Confirmed logical fields (absent !== null).
	 */
	public function __construct(
		public array $fields = [],
		public ?Key $key = null,
		public bool $deleted = false,
	) {
	}

	public static function empty(): self
	{
		static $empty = null;

		return $empty ??= new self();
	}
}
