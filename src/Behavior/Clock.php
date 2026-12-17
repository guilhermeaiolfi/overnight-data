<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use DateTimeImmutable;

class Clock
{
	public function now(): DateTimeImmutable
	{
		return new DateTimeImmutable();
	}
}
