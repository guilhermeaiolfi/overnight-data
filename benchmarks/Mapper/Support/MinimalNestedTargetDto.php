<?php

declare(strict_types=1);

namespace Benchmarks\ON\Data\Mapper\Support;

use ON\Data\Mapper\Attribute\MapCollection;

final class MinimalNestedTargetDto
{
	#[MapCollection(MinimalNestedChildTargetDto::class)]
	public array $children = [];
}
