<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\ORM\Hook\HooksInterface;

/** Install session-wide hooks once per flush, before any collection participates. */
interface FlushBehaviorInterface
{
	/** @param array<string, mixed> $options */
	public function registerFlush(HooksInterface $hooks, array $options, mixed $user): void;
}
