<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

/** @internal */
enum TemporalPart: string
{
	case Date = 'date';
	case Year = 'year';
	case Month = 'month';
	case Day = 'day';
	case Hour = 'hour';
}
