<?php

declare(strict_types=1);

namespace ON\Data\Query\Selection;

use ON\Data\Schema\RepresentationNode;

/** @internal Resolved against the selected relation on each compilation. */
final readonly class RelationFieldSelection implements RepresentationNode
{
	public function __construct(private string $name)
	{
	}

	public function getPath(): string
	{
		return $this->name;
	}
}
