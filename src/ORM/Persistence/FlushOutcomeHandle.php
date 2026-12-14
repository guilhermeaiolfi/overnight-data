<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

/**
 * Internal mutable completion cell backing a FlushResult's eventual outcome.
 *
 * @internal
 */
final class FlushOutcomeHandle
{
	public function __construct(
		private FlushOutcome $outcome = FlushOutcome::Pending,
	) {
	}

	public function get(): FlushOutcome
	{
		return $this->outcome;
	}

	public function settle(FlushOutcome $outcome): void
	{
		if ($this->outcome !== FlushOutcome::Pending || $outcome === FlushOutcome::Pending) {
			return;
		}

		$this->outcome = $outcome;
	}
}
