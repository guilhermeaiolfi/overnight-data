<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

/** Compose registrations without constructing handlers or installing hooks. */
interface BehaviorBundleInterface
{
	public function compose(BehaviorSet $behaviors): BehaviorSet;
}
