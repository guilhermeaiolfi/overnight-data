<?php

declare(strict_types=1);

namespace ON\Data\Operation;

enum Action: string
{
	case List = 'list';
	case Get = 'get';
	case Create = 'create';
	case Update = 'update';
	case Delete = 'delete';
}
