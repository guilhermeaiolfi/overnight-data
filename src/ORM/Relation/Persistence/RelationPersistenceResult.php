<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;

final class RelationPersistenceResult
{
	/** @var list<RelationStateInterface> */
	private array $changes;

	/** @var list<CommandInterface> */
	private array $commands;

	/** @var array<string, array<string, true>> */
	private array $recordDependencies;

	/** @var list<array{0: RelationPersistencePlannerInterface, 1: RelationInterface, 2: RelationStateInterface}> */
	private array $planned;

	/**
	 * @param list<RelationStateInterface> $changes
	 * @param list<CommandInterface> $commands
	 * @param array<string, array<string, true>> $recordDependencies
	 * @param list<array{0: RelationPersistencePlannerInterface, 1: RelationInterface, 2: RelationStateInterface}> $planned
	 * @param array<string, ExpectedAffectedRows> $deleteExpectations
	 */
	public function __construct(
		array $changes,
		array $commands,
		array $recordDependencies = [],
		array $planned = [],
		private readonly array $deleteExpectations = [],
	) {
		$this->changes = array_values($changes);
		$this->commands = array_values($commands);
		$this->recordDependencies = $recordDependencies;
		$this->planned = array_values($planned);
	}

	/**
	 * @return list<RelationStateInterface>
	 */
	public function getChanges(): array
	{
		return $this->changes;
	}

	/**
	 * @return list<CommandInterface>
	 */
	public function getCommands(): array
	{
		return $this->commands;
	}

	/**
	 * @return array<string, array<string, true>>
	 */
	public function getRecordDependencies(): array
	{
		return $this->recordDependencies;
	}

	public function onCommand(CommandInterface $command, RecordState $record): void
	{
		foreach ($this->planned as [$planner, $relation, $change]) {
			$planner->onCommand($command, $record, $relation, $change);
		}
	}

	public function getDeleteExpectation(RecordState $record): ?ExpectedAffectedRows
	{
		return $this->deleteExpectations[$record->getStateHash()] ?? null;
	}
}
