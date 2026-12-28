<?php

declare(strict_types=1);

namespace ON\Data\Record;

use ON\Data\Mapper\ValueSnapshot;
use ON\Data\Schema\ComputedNode;

/** @internal A managed occurrence retains its own confirmed inputs, including private joins. */
final readonly class ConfirmedComputation
{
	/** @var array<string, mixed> */
	private array $inputs;

	/** @param array<string, mixed> $inputs */
	public function __construct(private ComputedNode $node, array $inputs)
	{
		$this->inputs = ValueSnapshot::copyInputs($inputs, $node->getPath());
	}

	public function value(): mixed
	{
		return $this->node->evaluate(ValueSnapshot::copyInputs($this->inputs, $this->node->getPath()));
	}
}
