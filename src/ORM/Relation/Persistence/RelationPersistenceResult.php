<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Persistence;

use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Relation\RelationStateInterface;

final class RelationPersistenceResult
{
	/** @var list<RelationStateInterface> */
	private array $changes;

	/** @var list<CommandInterface> */
	private array $commands;

	/** @var array<string, list<string>> */
	private array $recordDependencies;

	/**
	 * @param list<RelationStateInterface> $changes
	 * @param list<CommandInterface> $commands
	 * @param array<string, list<string>> $recordDependencies
	 */
	public function __construct(array $changes, array $commands, array $recordDependencies = [])
	{
		$this->changes = array_values($changes);
		$this->commands = array_values($commands);
		$this->recordDependencies = $recordDependencies;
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
	 * @return array<string, list<string>>
	 */
	public function getRecordDependencies(): array
	{
		return $this->recordDependencies;
	}
}
