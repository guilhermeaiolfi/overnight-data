<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

enum FlushOutcome: string
{
	case Pending = 'pending';
	case Committed = 'committed';
	case RolledBack = 'rolled_back';
	case Indeterminate = 'indeterminate';
}
