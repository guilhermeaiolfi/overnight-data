<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

final class Month extends AbstractDatePartFunction
{
	public function part(): DatePart
	{
		return DatePart::Month;
	}
}
