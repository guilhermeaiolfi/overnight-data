<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;

interface LoaderInterface
{
	/**
	 * Return a callback to supply rows once all parent records are ready.
	 * Return null to inherit each parent batch unless input was already supplied.
	 */
	public function fetch(Load $load): ?Closure;

	/** Consume the current replayable batch, including an empty result. */
	public function load(Load $load): void;
}
