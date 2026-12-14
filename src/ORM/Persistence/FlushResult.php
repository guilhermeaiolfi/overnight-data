<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Representation\Sync\SyncPlan;

final class FlushResult
{
	/** @var list<SyncPlan> */
	private array $syncPlans;

	/** @var list<CommandResult> */
	private array $commandResults;

	/** @var list<ExecutedWrite> */
	private array $executedWrites;

	private FlushOutcomeHandle $outcome;

	/**
	 * @param list<SyncPlan> $syncPlans
	 * @param list<CommandResult> $commandResults
	 * @param list<ExecutedWrite> $executedWrites
	 */
	public function __construct(
		array $syncPlans,
		array $commandResults = [],
		array $executedWrites = [],
		FlushOutcome|FlushOutcomeHandle $outcome = FlushOutcome::Committed,
	) {
		$this->syncPlans = array_values($syncPlans);
		$this->executedWrites = array_values($executedWrites);
		if ($commandResults === [] && $this->executedWrites !== []) {
			$this->commandResults = array_map(
				static fn (ExecutedWrite $write): CommandResult => $write->result,
				$this->executedWrites,
			);
		} else {
			$this->commandResults = array_values($commandResults);
		}
		$this->outcome = $outcome instanceof FlushOutcomeHandle ? $outcome : new FlushOutcomeHandle($outcome);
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
		return $this->commandResults;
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
		return $this->outcome->get();
	}

	public function isPending(): bool
	{
		return $this->outcome->get() === FlushOutcome::Pending;
	}

	public function isCommitted(): bool
	{
		return $this->outcome->get() === FlushOutcome::Committed;
	}

	public function isRolledBack(): bool
	{
		return $this->outcome->get() === FlushOutcome::RolledBack;
	}

	public function isIndeterminate(): bool
	{
		return $this->outcome->get() === FlushOutcome::Indeterminate;
	}
}
