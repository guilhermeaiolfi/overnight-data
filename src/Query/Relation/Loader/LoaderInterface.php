<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Query\Relation\Load;

interface LoaderInterface
{
	/** Every match is determined by the declared links. */
	public const bool FOLLOWS_KEYS = false;

	public function fetch(Load $load): ?Closure;

	public function load(Load $load): void;
}
