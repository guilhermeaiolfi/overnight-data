<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableIconInterface extends IconInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	protected function defaultRuntimeClass(): string
	{
		return IconInterface::class;
	}
}
