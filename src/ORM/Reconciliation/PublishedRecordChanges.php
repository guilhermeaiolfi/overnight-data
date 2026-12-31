<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use function array_chunk;
use function array_filter;
use function array_values;
use function count;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\RelationNavigator;
use ON\Data\ORM\Relation\RelationSliceReconciler;
use ON\Data\ORM\Sync\SyncObservationSnapshot;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Query\Exception\RelationLoaderException;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use function spl_object_id;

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
			$mutations = $attempt->plan->getSubmittedMutations($command);
			if ($mutations === [] && ! $command->getCollection()->hasPrimaryKey()) {
				$uncertain[spl_object_id($command->getCollection())] = true;
			}
			foreach ($mutations as $mutation) {
				$name = $mutation->getRelation();
				if ($mutation instanceof RelationUnlink) {
					continue;
				}
				$owner = $attempt->getResult($mutation->getOwner());
				$key = $owner->getKey();
				if ($key === null || $store->isDeleted($owner)) {
					continue;
				}
				$relation = $owner->collection->getRelation($name);
				$path = $relation->getRelationPath();
				$keyless = array_filter($path->membershipCollections(), static fn (CollectionInterface $member) => ! $member->hasPrimaryKey());

				try {
					$links = RelationNavigator::keyNavigationPath($relation);
				} catch (RelationLoaderException) {
					// Loader validation belongs to reads.
					$links = [];
				}
				$singular = count($links) === 1 && $links[0]->cardinality->isSingle() && $links[0]->referenceSide === ReferenceSide::TARGET;
				if (! $keyless && ! $singular && ! $mutation instanceof RelationReplace) {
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
				if (! $singular && ! $observations?->observes($mutation->getOwner(), $name) && ! $observations?->observes($owner, $name)) {
					continue;
				}
				$batches[$id] ??= ['relation' => $relation, 'keys' => []];
				$batches[$id]['keys'][$identity] = $key->getValues();
			}
		}

		$memberships = [];
		foreach ($batches as ['relation' => $relation, 'keys' => $keys]) {
			foreach (self::verify($relation, $keys, $attempt, $store) as $identity => $membership) {
				$memberships[$identity][$relation->getName()] = $membership;
			}
		}

		return new self($attempt->getChangedFields(), $attempt->appliedUnlinks(), $memberships, $uncertain, $attempt);
	}

	/**
	 * Read scoped endpoints once across projections and merge eligible slices before commit.
	 *
	 * @param array<string|int, array<string, scalar>> $keys
	 * @return iterable<array-key, array{members: list<Record>, coverage: RelationCoverage}>
	 */
	private static function verify(RelationInterface $relation, array $keys, Attempt $attempt, RecordStore $store): iterable
	{
		$collection = $relation->getRelationPath()->getSource();
		$name = $relation->getName();
		foreach (array_chunk($keys, 100, true) as $chunk) {
			$query = $attempt->query($collection);
			$query->where(x()->inKeys($query, $collection->getPrimaryKey(), array_values($chunk), canonical: true));
			$query->getSelections()->clear();
			$selection = $query->relation($name)->separate();
			$selection->select($selection->all());
			$observed = $query->fetchMembership($name);
			foreach ($chunk as $identity => $_) {
				// A hidden owner is not an empty relation.
				$binding = $observed[$identity] ?? null;
				if ($binding === null) {
					yield $identity => ['members' => [], 'coverage' => RelationCoverage::Unknown];

					continue;
				}
				foreach ($binding->getSteps() as $step) {
					foreach ($step['members'] as $record) {
						if ($record->hasKey()) {
							$store->ingest($record->collection, $record->getFields(), $record);
						}
					}
				}
				RelationSliceReconciler::reconcile($relation, $binding, $store);

				yield $identity => ['members' => $binding->getMembers(), 'coverage' => $binding->getCoverage()];
			}
		}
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
