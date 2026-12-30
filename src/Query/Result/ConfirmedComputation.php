<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Schema\ComputedNode;
use ON\Data\Support\Exception\ImmutableValueException;
use ON\Data\Support\ImmutableValue;

/** @internal A managed occurrence retains its own confirmed inputs, including private joins. */
final readonly class ConfirmedComputation
{
	/** @var array<string, mixed> */
	private array $inputs;

	/** @param array<string, mixed> $inputs */
	public function __construct(private ComputedNode $node, array $inputs)
	{
		try {
			$this->inputs = ImmutableValue::isolateArray($inputs);
		} catch (ImmutableValueException $error) {
			throw new ImmutableValueException(
				"Cannot isolate inputs for computed '{$this->node->getPath()}': {$error->getMessage()}",
				0,
				$error,
			);
		}
	}

	public function value(): mixed
	{
		return $this->node->evaluate($this->inputs);
	}
}
