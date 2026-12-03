<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\SessionContext;

final class PersistenceContext
{
	/** @var array<string, array{values: array<string, mixed>, removed: bool}> */
	private array $initialRecords = [];

	/** @var array<string, array<string, true>> */
	private array $recordDependencies = [];

	/** @var array<string, ExpectedAffectedRows> */
	private array $deleteExpectations = [];

	public function __construct(
		private SessionContext $session,
		private CommandBuffer $commands,
	) {
		foreach ($session->getRecords()->getAll() as $record) {
			$this->initialRecords[$record->getStateHash()] = [
				'values' => $record->getValues(),
				'removed' => $record->isRemoved(),
			];
		}
	}

	/** @return array<string, mixed> Record values at the start of relation planning. */
	public function getInitialValues(RecordState $record): array
	{
		return $this->initialRecords[$record->getStateHash()]['values'] ?? $record->getOriginalValues();
	}

	public function wasRemoved(RecordState $record): bool
	{
		return $this->initialRecords[$record->getStateHash()]['removed'] ?? false;
	}

	public function assertManagedRecord(RecordState $record, RelationInterface $relation, string $role): void
	{
		if ($this->getRecords()->getByStateHash($record->getStateHash()) !== $record) {
			throw new RelationPersistenceException(sprintf(
				"Relation '%s' %s RecordState is not managed by the session.",
				$relation->getName(),
				$role,
			));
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

	/**
	 * @param array<string, mixed> $values
	 * @param list<string> $matchBy
	 */
	public function insertRecord(CollectionInterface $collection, array $values, array $matchBy = []): RecordState
	{
		$record = RecordState::new($collection, $values, $matchBy);
		$this->getRecords()->add($record);

		return $record;
	}

	/** @param array<string, mixed> $identity */
	public function removeIfPresent(CollectionInterface $collection, array $identity): RecordState
	{
		$record = $this->getRecords()->bindMatching($collection, $identity);
		if (! $record->isRemoved()) {
			$record->markRemoved($identity);
			$this->deleteExpectations[$record->getStateHash()] = ExpectedAffectedRows::zeroOrOne();
		}

		return $record;
	}

	/** @return array<string, ExpectedAffectedRows> */
	public function getDeleteExpectations(): array
	{
		return $this->deleteExpectations;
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
