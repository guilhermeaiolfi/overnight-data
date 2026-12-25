<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationLoadBranch;

interface LoaderInterface
{
	/** Every match is determined by the declared links. */
	public const bool FOLLOWS_KEYS = false;

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void;
}
