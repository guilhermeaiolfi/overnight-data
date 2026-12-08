<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

final class Year extends AbstractDatePartFunction
{
	public function part(): DatePart
	{
		return DatePart::Year;
	}
}
