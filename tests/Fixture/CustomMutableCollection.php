<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\Collection\MutableCollection;

final class CustomMutableCollection extends MutableCollection
{
	protected function defaultRuntimeClass(): string
	{
		return CustomCollection::class;
	}
}
