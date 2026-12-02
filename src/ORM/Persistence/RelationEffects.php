<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Record\RecordState;

final class RelationEffects
{
	/** @var list<PlannedRecordWrite> */
	private array $writes = [];

	/** @var array<string, RecordState> */
	private array $removals = [];

	/** @var list<CommandInterface> */
	private array $commands = [];

	/** @var array<string, array<string, true>> */
	private array $recordDependencies = [];

	/** @param array<string, mixed> $values */
	public function write(RecordState $record, array $values): void
	{
		if ($values !== []) {
			$this->writes[] = new PlannedRecordWrite($record, $values);
		}
	}

	public function remove(RecordState $record): void
	{
		$this->removals[$record->getStateHash()] = $record;
	}

	/** Add a standalone command for a row outside the session's record store. */
	public function addCommand(CommandInterface $command): void
	{
		$this->commands[] = $command;
	}

	public function requireRecordOrder(RecordState $before, RecordState $after): void
	{
		if ($before !== $after) {
			$this->recordDependencies[$after->getStateHash()][$before->getStateHash()] = true;
		}
	}

	/** @return list<PlannedRecordWrite> */
	public function getWrites(): array
	{
		return $this->writes;
	}

	/** @return list<RecordState> */
	public function getRemovals(): array
	{
		return array_values($this->removals);
	}

	/** @return list<CommandInterface> Commands for rows outside the session's record store. */
	public function getCommands(): array
	{
		return $this->commands;
	}

	/** @return array<string, array<string, true>> */
	public function getRecordDependencies(): array
	{
		return $this->recordDependencies;
	}

	public function applyRecordChanges(): void
	{
		foreach ($this->writes as $write) {
			$write->record->setValues($write->values);
		}

		foreach ($this->removals as $record) {
			if (! $record->isRemoved()) {
				$record->markRemoved();
			}
		}
	}
}
