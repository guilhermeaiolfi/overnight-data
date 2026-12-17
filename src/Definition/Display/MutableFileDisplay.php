<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\MutableDefinitionInterface;

class MutableFileDisplay extends FileDisplay implements MutableDefinitionInterface
{
	use MutableDisplayTrait;

	protected function defaultRuntimeClass(): string
	{
		return FileDisplay::class;
	}
}
