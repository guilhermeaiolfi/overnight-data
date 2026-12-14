<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Representation\Sync\SyncPlan;

final class FlushResult
{
	/** @var list<SyncPlan> */
	private array $syncPlans;

	/** @var list<ExecutedWrite> */
	private array $executedWrites;

	/**
	 * @param list<SyncPlan> $syncPlans
	 * @param list<ExecutedWrite> $executedWrites
	 */
	public function __construct(
		array $syncPlans,
		array $executedWrites = [],
		private FlushOutcome $outcome = FlushOutcome::Committed,
	) {
		$this->syncPlans = array_values($syncPlans);
		$this->executedWrites = array_values($executedWrites);
	}

	/** @internal */
	public function settle(FlushOutcome $outcome): bool
	{
		if ($this->outcome !== FlushOutcome::Pending) {
			return false;
		}

		$this->outcome = $outcome;

		return true;
	}

	/**
	 * @return list<SyncPlan>
	 */
	public function getSyncPlans(): array
	{
		return $this->syncPlans;
	}

	/**
	 * @return list<CommandResult>
	 */
	public function getCommandResults(): array
	{
		return array_map(
			static fn (ExecutedWrite $write): CommandResult => $write->result,
			$this->executedWrites,
		);
	}

	/**
	 * @return list<ExecutedWrite>
	 */
	public function getExecutedWrites(): array
	{
		return $this->executedWrites;
	}

	public function getOutcome(): FlushOutcome
	{
		return $this->outcome;
	}

	public function isPending(): bool
	{
		return $this->outcome === FlushOutcome::Pending;
	}

	public function isCommitted(): bool
	{
		return $this->outcome === FlushOutcome::Committed;
	}

	public function isRolledBack(): bool
	{
		return $this->outcome === FlushOutcome::RolledBack;
	}

	public function isIndeterminate(): bool
	{
		return $this->outcome === FlushOutcome::Indeterminate;
	}
}
