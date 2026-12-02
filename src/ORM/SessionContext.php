<?php

declare(strict_types=1);

namespace ON\Data\ORM;

use ON\Data\Key;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\Representation\Sync\RepresentationAttachmentMode;
use ON\Data\ORM\Representation\Sync\RepresentationIntent;
use ON\Data\ORM\Representation\Sync\RepresentationIntentStore;

final class SessionContext
{
	private RecordStateStore $records;
	private RepresentationStateStore $representations;
	private RepresentationIntentStore $intents;
	private RelationStateStore $relations;

	public function __construct(
		?RecordStateStore $records = null,
		?RepresentationStateStore $representations = null,
		?RelationStateStore $relations = null,
		?RepresentationIntentStore $intents = null,
	) {
		$this->records = $records ?? new RecordStateStore();
		$this->representations = $representations ?? new RepresentationStateStore();
		$this->intents = $intents ?? new RepresentationIntentStore();
		$this->relations = $relations ?? new RelationStateStore();
	}

	public function getIntents(): RepresentationIntentStore
	{
		return $this->intents;
	}

	public function getRecords(): RecordStateStore
	{
		return $this->records;
	}

	public function getRepresentations(): RepresentationStateStore
	{
		return $this->representations;
	}

	public function getRelations(): RelationStateStore
	{
		return $this->relations;
	}

	public function attachRepresentation(
		object $representation,
		RepresentationState $state,
		RepresentationAttachmentMode $mode = RepresentationAttachmentMode::Add,
	): RepresentationState {
		$state->getSchema()->assertWritable();
		if ($mode === RepresentationAttachmentMode::Add && $this->representations->has($representation)) {
			throw new SyncException('Cannot attach representation because it is already tracked.');
		}

		foreach ($state->getUniqueRecords() as $record) {
			$this->records->add($record);
		}
		if ($mode === RepresentationAttachmentMode::Replace) {
			$this->representations->remove($representation);
		}
		$this->representations->add($representation, $state);

		return $state;
	}

	public function clear(): void
	{
		$this->records->clear();
		$this->representations->clear();
		$this->intents->clear();
		$this->relations->clear();
	}

	/**
	 * @internal
	 *
	 * @return array{
	 *     records: list<array{0: RecordState, 1: array{
	 *         key: Key|null,
	 *         lifecycle: RecordLifecycle,
	 *         originalValues: array<string, mixed>,
	 *         values: array<string, mixed>
	 *     }}>,
	 *     representations: list<array{0: object, 1: RepresentationState, 2: array<string, mixed>}>,
	 *     relations: list<array{0: RelationStateInterface, 1: array<string, mixed>|null}>,
	 *     intents: list<array{0: object, 1: RepresentationIntent}>,
	 * }
	 */
	public function createSnapshot(): array
	{
		$records = [];
		foreach ($this->records->getAll() as $record) {
			$records[] = [$record, $record->createPersistenceSnapshot()];
		}

		$representations = [];
		foreach ($this->representations->getAll() as $representation => $state) {
			$representations[] = [$representation, $state, $state->snapshotBaselines()];
		}

		$relations = [];
		foreach ($this->relations->getAll() as $relation) {
			$relationSnapshot = ($relation instanceof ToManyRelationState || $relation instanceof ToOneRelationState)
				? $relation->createSnapshot()
				: null;
			$relations[] = [$relation, $relationSnapshot];
		}

		$intents = [];
		foreach ($this->intents->getAll() as $representation => $intent) {
			$intents[] = [$representation, clone $intent];
		}

		return [
			'records' => $records,
			'representations' => $representations,
			'relations' => $relations,
			'intents' => $intents,
		];
	}

	/**
	 * @internal
	 *
	 * @param array{
	 *     records: list<array{0: RecordState, 1: array{
	 *         key: Key|null,
	 *         lifecycle: RecordLifecycle,
	 *         originalValues: array<string, mixed>,
	 *         values: array<string, mixed>
	 *     }}>,
	 *     representations: list<array{0: object, 1: RepresentationState, 2: array<string, mixed>}>,
	 *     relations: list<array{0: RelationStateInterface, 1: array<string, mixed>|null}>,
	 *     intents: list<array{0: object, 1: RepresentationIntent}>,
	 * } $snapshot
	 */
	public function restoreSnapshot(array $snapshot): void
	{
		$this->records->clear();
		foreach ($snapshot['records'] as [$record, $recordSnapshot]) {
			$record->restorePersistenceSnapshot($recordSnapshot);
			$this->records->add($record);
		}

		$this->representations->clear();
		foreach ($snapshot['representations'] as [$representation, $state, $baselines]) {
			$state->restoreBaselines($baselines);
			$this->representations->add($representation, $state);
		}

		$this->relations->clear();
		foreach ($snapshot['relations'] as [$relation, $relationSnapshot]) {
			if (($relation instanceof ToManyRelationState || $relation instanceof ToOneRelationState) && $relationSnapshot !== null) {
				/** @var array<string, mixed> $relationSnapshot */
				if ($relation instanceof ToManyRelationState) {
					/** @var array{knownItems: array<string, RecordState>, baselineKnownItems: array<string, RecordState>, added: array<string, RecordState>, removed: array<string, RecordState>, loadState: string, unkeyedRecords: array<string, RecordState>} $relationSnapshot */
					$relation->restoreSnapshot($relationSnapshot);
				} else {
					/** @var array{baselineTarget: RecordState|null, target: RecordState|null, baselineKnown: bool, assigned: bool} $relationSnapshot */
					$relation->restoreSnapshot($relationSnapshot);
				}
			}
			$this->relations->add($relation);
		}

		$this->intents->clear();
		foreach ($snapshot['intents'] as [$representation, $intent]) {
			$this->intents->set($representation, clone $intent);
		}
	}
}
