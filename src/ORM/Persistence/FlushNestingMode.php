<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

enum FlushNestingMode: string
{
	case Outermost = 'outermost';
	case AllowSavepoint = 'allow_savepoint';
}
