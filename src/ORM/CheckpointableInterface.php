<?php

declare(strict_types=1);

namespace ON\Data\ORM;

use Closure;

/** @internal */
interface CheckpointableInterface
{
	/**
	 * Capture state for repeatable, in-place restoration.
	 *
	 * @return Closure(): void
	 */
	public function checkpoint(): Closure;
}
