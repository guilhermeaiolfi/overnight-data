<?php

declare(strict_types=1);

namespace ON\Data\ORM\Behavior;

use ON\Data\ORM\Hook\HooksInterface;

/** BehaviorInterface reutilizável: registra hooks usando exatamente o mesmo contrato HooksInterface::on(). */
interface BehaviorInterface
{
	public function register(HooksInterface $hooks): void;
}
