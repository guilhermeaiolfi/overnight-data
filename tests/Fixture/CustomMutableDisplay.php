<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\Display\MutableFormattedDisplay;

final class CustomMutableDisplay extends MutableFormattedDisplay
{
	protected function defaultRuntimeClass(): string
	{
		return CustomDisplay::class;
	}
}
