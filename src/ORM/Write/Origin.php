<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

enum Origin: string
{
	case User = 'user';
	case Inferred = 'inferred';
	case Behavior = 'behavior';
	case Database = 'database';
}
