<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\RelationLink;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;

/**
 * Transactional endpoint membership for paths that cannot be navigated from stored rows.
 *
 * @internal
 * @phpstan-type Membership array{members: list<Record>, coverage: RelationCoverage}
 */
final class RelationReadback
{
	/** @var array<int, array{relation: RelationInterface, keys: array<array-key, array<string, scalar>>}> */
	private array $batches = [];

	/** @var array<array-key, array<string, Membership>> */
	private array $memberships = [];

	/** @var array<int, true> Direct writes without evidence of which owners changed. */
	private array $uncertain = [];

	public function observe(ChangeSet $change, RepresentationTracker $tracker): void
	{
		$collection = $change->getCollection();
		if (! $collection->hasPrimaryKey()) {
			$this->uncertain[spl_object_id($collection)] = true;

			return;
		}
		$owner = $change->getRecord();
		$key = $owner?->getKey();
		if ($key === null) {
			return;
		}
		foreach ($change->getRelations() as $delta) {
			// An applied, targeted unlink already identifies the removed endpoint.
			if ($delta instanceof RelationLink && $delta->action === 'unlink') {
				continue;
			}
			$name = $delta->relation;
			$relation = $collection->getRelation($name);
			$path = $relation->getRelationPath();
			if (! array_filter($path->membershipCollections(), static fn (CollectionInterface $member) => ! $member->hasPrimaryKey())) {
				continue;
			}
			foreach ($tracker->getProjections($owner) as $tracked) {
				foreach ($tracked->relationBaselines as $property => $baseline) {
					if (($baseline['relationName'] ?? $property) !== $name) {
						continue;
					}
					$id = spl_object_id($relation);
					$this->batches[$id] ??= ['relation' => $relation, 'keys' => []];
					$this->batches[$id]['keys'][$owner->getIdentityHash()] = $key->getValues();

					break 2;
				}
			}
		}
	}

	/** Read final membership once per batch. An invisible owner is not a proven empty relation. */
	public function fetch(Session $session): void
	{
		foreach ($this->batches as ['relation' => $relation, 'keys' => $keys]) {
			$collection = relationOwnerCollection($relation);
			$name = $relation->getName();
			foreach (array_chunk($keys, 100) as $chunk) {
				$query = $session->query($collection);
				$query->where(x()->inKeys($query, $collection->getPrimaryKey(), $chunk, canonical: true));
				$query->getSelections()->clear();
				$selection = $query->relation($name)->separate();
				$selection->select($selection->all());
				foreach ($query->fetchRepresentations() as $root) {
					$binding = $root->getRelation($name);
					if ($binding !== null) {
						$this->memberships[$root->getRootRecord()->getIdentityHash()][$name] = [
							'members' => $binding->getMembers(),
							'coverage' => $binding->getCoverage(),
						];
					}
				}
			}
		}
	}

	/** @return Membership|null */
	public function getMembership(Record $owner, RelationInterface $relation): ?array
	{
		$id = $owner->getIdentityHash();
		$membership = $this->memberships[$id][$relation->getName()] ?? null;
		if ($membership !== null) {
			return $membership;
		}
		if (isset($this->batches[spl_object_id($relation)]['keys'][$id])) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}
		if ($this->uncertain !== []) {
			foreach ($relation->getRelationPath()->membershipCollections() as $member) {
				if (isset($this->uncertain[spl_object_id($member)])) {
					return ['members' => [], 'coverage' => RelationCoverage::Unknown];
				}
			}
		}

		return null;
	}
}
