<?php

declare(strict_types=1);

namespace ON\Data\Query\QueryFunction\Standard\Temporal;

/** @internal */
abstract class AbstractDatePartFunction extends AbstractTemporalFunction
{
	abstract public function part(): DatePart;
}
