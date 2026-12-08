<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

final class Hour extends AbstractTemporalFunction
{
	public function part(): TemporalPart
	{
		return TemporalPart::Hour;
	}
}
