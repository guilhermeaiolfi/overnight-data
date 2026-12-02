<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\SessionContext;

final class PersistenceContext
{
	/** @var array<string, array<string, true>> */
	private array $recordDependencies = [];

	/** @var array<string, list<array{referenced: ?RecordState, precondition: RowPreconditionInterface}>> */
	private array $recordPreconditions = [];

	public function __construct(
		private SessionContext $session,
		private CommandBuffer $commands,
	) {
	}

	public function getSession(): SessionContext
	{
		return $this->session;
	}

	public function getRecords(): RecordStateStore
	{
		return $this->session->getRecords();
	}

	public function getRepresentations(): RepresentationStateStore
	{
		return $this->session->getRepresentations();
	}

	public function getRelations(): RelationStateStore
	{
		return $this->session->getRelations();
	}

	public function getCommands(): CommandBuffer
	{
		return $this->commands;
	}

	public function requirePrecondition(
		RecordState $record,
		RowPreconditionInterface $precondition,
		?RecordState $referencedRecord = null,
	): void {
		$this->recordPreconditions[$record->getStateHash()][] = [
			'referenced' => $referencedRecord,
			'precondition' => $precondition,
		];
	}

	/**
	 * @return array<string, list<RowPreconditionInterface>>
	 */
	public function getRecordPreconditions(): array
	{
		$preconditions = [];
		foreach ($this->recordPreconditions as $recordHash => $entries) {
			$preconditions[$recordHash] = array_column($entries, 'precondition');
		}

		return $preconditions;
	}

	public function requireRecordOrder(RecordState $before, RecordState $after): void
	{
		$beforeHash = $before->getStateHash();
		$afterHash = $after->getStateHash();
		if ($beforeHash === $afterHash) {
			return;
		}

		$this->recordDependencies[$afterHash][$beforeHash] = true;
	}

	/**
	 * @return array<string, array<string, true>>
	 */
	public function getRecordDependencies(): array
	{
		$dependencies = $this->recordDependencies;
		foreach ($this->recordPreconditions as $recordHash => $entries) {
			foreach ($entries as ['referenced' => $referenced, 'precondition' => $precondition]) {
				if (! $referenced instanceof RecordState || ! $precondition instanceof RelatedRowPrecondition) {
					continue;
				}

				$referencedHash = $referenced->getStateHash();
				if (
					$recordHash !== $referencedHash
					&& ($referenced->isRemoved() || array_intersect($referenced->getDirtyFields(), $precondition->keys->getLeftFields()) !== [])
				) {
					$dependencies[$referencedHash][$recordHash] = true;
				}
			}
		}

		return $dependencies;
	}
}
