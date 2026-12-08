<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Mapper\Attribute\MapCollection;

final class RecursiveNode
{
	#[MapCollection(RecursiveNode::class)]
	public array $children = [];
}
