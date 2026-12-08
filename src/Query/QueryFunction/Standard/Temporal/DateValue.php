<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

final class DateValue extends AbstractTemporalFunction
{
	public function part(): TemporalPart
	{
		return TemporalPart::Date;
	}
}
