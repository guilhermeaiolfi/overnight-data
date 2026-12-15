<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Representation\Sync\SyncPlan;

final readonly class FlushResult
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
		private ChangeSet $changeSet = new ChangeSet(),
	) {
		$this->syncPlans = array_values($syncPlans);
		$this->executedWrites = array_values($executedWrites);
	}

	public function getChangeSet(): ChangeSet
	{
		return $this->changeSet;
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
}
