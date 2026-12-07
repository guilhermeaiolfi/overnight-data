<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

enum RowEffectOperation: string
{
	case Insert = 'insert';
	case Update = 'update';
	case Delete = 'delete';
}
