<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/**
 * A read-only projection. Implementations must be immutable and stateless.
 * Only the declared logical input fields are supplied, in canonical PHP.
 */
interface ComputedNode extends RepresentationNode, ProjectionSelection
{
	/** @return list<string> */
	public function inputs(): array;

	/** @param array<string, mixed> $values */
	public function evaluate(array $values): mixed;
}
