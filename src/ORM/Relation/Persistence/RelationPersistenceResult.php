<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\RowPreconditionInterface;
use ON\Data\ORM\Relation\RelationStateInterface;

final class RelationPersistenceResult
{
	/** @var list<RelationStateInterface> */
	private array $changes;

	/** @var list<CommandInterface> */
	private array $commands;

	/** @var array<string, array<string, true>> */
	private array $recordDependencies;

	/** @var array<string, list<RowPreconditionInterface>> */
	private array $recordPreconditions;

	/**
	 * @param list<RelationStateInterface> $changes
	 * @param list<CommandInterface> $commands
	 * @param array<string, array<string, true>> $recordDependencies
	 * @param array<string, list<RowPreconditionInterface>> $recordPreconditions
	 */
	public function __construct(
		array $changes,
		array $commands,
		array $recordDependencies = [],
		array $recordPreconditions = [],
	) {
		$this->changes = array_values($changes);
		$this->commands = array_values($commands);
		$this->recordDependencies = $recordDependencies;
		$this->recordPreconditions = $recordPreconditions;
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

	/**
	 * @return array<string, list<RowPreconditionInterface>>
	 */
	public function getRecordPreconditions(): array
	{
		return $this->recordPreconditions;
	}
}
