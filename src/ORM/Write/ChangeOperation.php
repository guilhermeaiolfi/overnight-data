<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

enum ChangeOperation: string
{
	case Create = 'create';
	case Update = 'update';
	case Delete = 'delete';
}
