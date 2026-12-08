<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

enum DatePart: string
{
	case Year = 'year';
	case Month = 'month';
	case Day = 'day';
	case Hour = 'hour';
}
