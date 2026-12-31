<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;

/** Collection schema hooks, resolved once per definition build. */
abstract class BehaviorDefinition
{
	/**
	 * Mutate the working collection schema during {@see Definitions::build()}
	 * before relation foreign-key generation.
	 *
	 * @param array<string, mixed> $options
	 */
	public function define(Collection $collection, array $options): void
	{
	}

	/**
	 * Validate or finalize behavior invariants on the working collection after
	 * relation foreign-key generation has populated derived fields.
	 *
	 * @param array<string, mixed> $options
	 */
	public function validate(Collection $collection, array $options): void
	{
	}
}
