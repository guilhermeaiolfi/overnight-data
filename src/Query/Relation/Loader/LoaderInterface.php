<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;

interface LoaderInterface
{
	/** Every match is determined by the declared links. */
	public const bool FOLLOWS_KEYS = false;

	/**
	 * Prepare the level before execution. Reserve independent input to run deferred work
	 * once for all owners. Otherwise the work runs with each inherited batch.
	 */
	public function fetch(Load $load): ?Closure;

	/** Consume the current replayable batch, including an empty result. */
	public function load(Load $load): void;
}
