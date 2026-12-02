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

	/** @var list<PlannedRecordWrite> */
	private array $recordWrites = [];

	/** @var array<string, RecordState> */
	private array $recordRemovals = [];

	public function __construct(
		private SessionContext $session,
		private CommandBuffer $commands,
	) {
	}

	public function writeField(RecordState $record, string $field, mixed $value): void
	{
		$this->writeFields($record, [$field => $value]);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	public function writeFields(RecordState $record, array $values): void
	{
		if ($values === []) {
			return;
		}

		$this->recordWrites[] = new PlannedRecordWrite($record, $values);
	}

	public function removeRecord(RecordState $record): void
	{
		$this->recordRemovals[$record->getStateHash()] = $record;
	}

	/**
	 * @return list<PlannedRecordWrite>
	 */
	public function getRecordWrites(): array
	{
		return $this->recordWrites;
	}

	/**
	 * @return list<RecordState>
	 */
	public function getRecordRemovals(): array
	{
		return array_values($this->recordRemovals);
	}

	public function apply(): void
	{
		foreach ($this->recordWrites as $write) {
			$write->record->setValues($write->values);
		}

		foreach ($this->recordRemovals as $record) {
			if (! $record->isRemoved()) {
				$record->markRemoved();
			}
		}
	}

	public function requireRecordOrder(RecordState $before, RecordState $after): void
	{
		if ($before === $after) {
			return;
		}

		$this->recordDependencies[$after->getStateHash()][$before->getStateHash()] = true;
	}

	/**
	 * @return array<string, array<string, true>>
	 */
	public function getRecordDependencies(): array
	{
		return $this->recordDependencies;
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
}
