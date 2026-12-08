<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

final class Hour extends AbstractDatePartFunction
{
	public function part(): DatePart
	{
		return DatePart::Hour;
	}
}
