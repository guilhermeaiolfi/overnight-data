<?php

declare(strict_types=1);

namespace ON\Data\ORM\Behavior;

use ON\Data\ORM\Hook\Hooks;

/** Behavior reutilizável: registra hooks usando exatamente o mesmo contrato Hooks::on(). */
interface Behavior
{
	public function register(Hooks $hooks): void;
}
