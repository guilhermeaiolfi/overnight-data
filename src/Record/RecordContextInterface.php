<?php

declare(strict_types=1);

namespace ON\Data\Record;

use OutOfBoundsException;

/**
 * Opaque contextual reader attached weakly to a {@see Record}.
 */
interface RecordContextInterface
{
	public function has(string $path): bool;

	/** @throws OutOfBoundsException */
	public function get(string $path): mixed;
}
