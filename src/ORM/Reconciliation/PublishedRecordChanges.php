<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\RelationDispatcher;
use ON\Data\ORM\Sync\SyncObservationSnapshot;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;

/**
 * Changes confirmed by one attempt and published before DTO reconciliation.
 *
 * @internal
 */
final readonly class PublishedRecordChanges
{
	/**
	 * @param array<int, true> $uncertain Uncorrelated writes to keyless collections.
	 * @param array<array-key, array<string, true>> $fields Logical fields by row identity.
	 * @param array<array-key, array<string, array{members: list<Record>, coverage: RelationCoverage}>> $memberships
	 * @param array<array-key, array<string, array<array-key, true>>> $unlinks Target identities by owner identity and relation name.
	 */
	private function __construct(
		public array $fields,
		public array $unlinks,
		private array $memberships,
		private array $uncertain,
		private Attempt $attempt,
	) {
	}

	/** After the last command, while scoped verification can still abort the transaction. */
	public static function capture(Attempt $attempt, RecordStore $store, ?SyncObservationSnapshot $observations): self
	{
		$batches = [];
		$uncertain = [];
		foreach ($attempt->getOutcomes() as $outcome) {
			$command = $outcome->command;
			$mutations = $attempt->plan->getMutations($command);
			if ($mutations === [] && ! $command->getCollection()->hasPrimaryKey()) {
				$uncertain[spl_object_id($command->getCollection())] = true;
			}
			foreach ($mutations as $mutation) {
				$name = $mutation->source?->relation;
				if ($name === null || $mutation->action === 'unlink') {
					continue;
				}
				$owner = $attempt->getResult($mutation->owner);
				$key = $owner->getKey();
				if ($key === null || $store->isDeleted($owner)) {
					continue;
				}
				$relation = $owner->collection->getRelation($name);
				$path = $relation->getRelationPath();
				$keyless = array_filter($path->membershipCollections(), static fn (CollectionInterface $member) => ! $member->hasPrimaryKey());
				$links = $path->navigationPath();
				$singular = count($links) === 1 && $links[0]->cardinality->isSingle() && $links[0]->referenceSide === ReferenceSide::TARGET;
				if (! $keyless && ! $singular && $mutation->action !== 'replace') {
					continue;
				}
				$id = spl_object_id($relation);
				$identity = $owner->getIdentity();
				if (isset($batches[$id]['keys'][$identity])) {
					continue;
				}
				if (! $keyless && $store->followPath($owner, $links)['coverage'] === RelationCoverage::Full) {
					continue;
				}
				// A singular inverse needs a complete baseline before its next mutation.
				if (! $singular && ! $observations?->observes($mutation->owner, $name)) {
					continue;
				}
				$batches[$id] ??= ['relation' => $relation, 'keys' => []];
				$batches[$id]['keys'][$identity] = $key->getValues();
			}
		}

		$memberships = [];
		foreach ($batches as ['relation' => $relation, 'keys' => $keys]) {
			foreach (RelationDispatcher::verify($relation, $keys, $attempt, $store) as $identity => $membership) {
				$memberships[$identity][$relation->getName()] = $membership;
			}
		}

		return new self($attempt->getChangedFields(), $attempt->appliedUnlinks(), $memberships, $uncertain, $attempt);
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage}|null */
	public function getMembership(Record $owner, RelationInterface $relation): ?array
	{
		$membership = $this->memberships[$owner->getIdentity()][$relation->getName()] ?? null;
		if ($membership === null && $this->uncertain !== []) {
			foreach ($relation->getRelationPath()->membershipCollections() as $member) {
				if (isset($this->uncertain[spl_object_id($member)])) {
					return ['members' => [], 'coverage' => RelationCoverage::Unknown];
				}
			}
		}

		return $membership;
	}

	public function getRecord(Record $target): Record
	{
		$result = $this->attempt->getResult($target);

		return $this->attempt->recordStore?->getCurrent($result) ?? $result;
	}
}
