<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

/** Its parent needs a source row before it can resolve this name. */
final readonly class DeferredMember
{
	public function __construct(public string $name)
	{
	}
}
