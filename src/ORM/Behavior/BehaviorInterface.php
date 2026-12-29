<?php

declare(strict_types=1);

namespace ON\Data\ORM\Behavior;

use ON\Data\ORM\Hook\HooksInterface;

/** Reusable BehaviorInterface: registers hooks using the same HooksInterface::on() contract. */
interface BehaviorInterface
{
	public function register(HooksInterface $hooks): void;
}
