<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;

interface LoaderInterface
{
	/**
	 * Return a callback to supply rows once all parent records are ready.
	 * The callback may return an iterable, set rows or batches, or return another callback.
	 * Return null from fetch() to inherit each parent batch unless input was already supplied.
	 */
	public function fetch(Load $load): ?Closure;

	/** Consume the current replayable batch, including an empty result. */
	public function load(Load $load): void;
}
