<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Schema\ComputedNode;

/** @internal A managed occurrence retains its own confirmed inputs, including private joins. */
final readonly class ConfirmedComputation
{
	/** @param array<string, mixed> $inputs */
	public function __construct(private ComputedNode $node, private array $inputs)
	{
	}

	public function value(): mixed
	{
		return $this->node->evaluate($this->inputs);
	}
}
