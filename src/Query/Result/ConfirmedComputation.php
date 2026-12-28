<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Schema\ComputedNode;
use ON\Data\Support\Exception\ValueSnapshotException;
use ON\Data\Support\ValueSnapshot;

/** @internal A managed occurrence retains its own confirmed inputs, including private joins. */
final readonly class ConfirmedComputation
{
	/** @var array<string, mixed> */
	private array $inputs;

	/** @param array<string, mixed> $inputs */
	public function __construct(private ComputedNode $node, array $inputs)
	{
		$this->inputs = $this->isolateInputs($inputs);
	}

	public function value(): mixed
	{
		return $this->node->evaluate($this->isolateInputs($this->inputs));
	}

	/**
	 * @param array<string, mixed> $inputs
	 * @return array<string, mixed>
	 */
	private function isolateInputs(array $inputs): array
	{
		try {
			/** @var array<string, mixed> */
			return ValueSnapshot::copy($inputs);
		} catch (ValueSnapshotException $error) {
			throw new ValueSnapshotException(
				"Cannot isolate inputs for computed '{$this->node->getPath()}': {$error->getMessage()}",
				0,
				$error,
			);
		}
	}
}
