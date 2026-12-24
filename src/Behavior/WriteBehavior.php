<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Hook\Hooks;

/** Registers collection-local V2 hooks for one flush attempt. */
interface WriteBehavior
{
	/** @param array<string, mixed> $options */
	public function register(Hooks $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void;
}
