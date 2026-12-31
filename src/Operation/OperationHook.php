<?php

declare(strict_types=1);

namespace ON\Data\Operation;

enum OperationHook
{
	case Handle;
	case Scope;
	case Permission;
}
