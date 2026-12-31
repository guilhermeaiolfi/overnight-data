<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Attribute;
use ON\Data\Operation\OperationHook;
use ON\Data\ORM\Hook\HookPointInterface;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class On
{
	public function __construct(public OperationHook|HookPointInterface $point)
	{
	}
}
