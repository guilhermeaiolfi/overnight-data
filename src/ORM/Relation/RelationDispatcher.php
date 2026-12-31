<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordNavigatorInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use RuntimeException;
use function sprintf;

final class RelationDispatcher
{
	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public static function navigate(
		RelationInterface $relation,
		Record $owner,
		RecordIndexInterface $recordStore,
		ServiceResolverInterface $services,
	): array {
		$loader = LoaderResolver::getLoaderClass($relation);
		if ($loader !== null && is_a($loader, RecordNavigatorInterface::class, true)) {
			if ($recordStore->isDeleted($owner)) {
				return ['members' => [], 'coverage' => RelationCoverage::Unknown];
			}
			$navigator = $services->resolve($loader);
			if (! $navigator instanceof RecordNavigatorInterface) {
				throw new RuntimeException("Loader for '{$relation->getName()}' must resolve to a record navigator.");
			}

			return $navigator->navigate($relation, $owner, $recordStore);
		}

		$links = $loader !== null && is_a($loader, MatchesByKeyInterface::class, true) ? $relation->getRelationPath()->navigationPath() : [];

		return $recordStore->followPath($owner, $links);
	}

	/**
	 * Read scoped endpoints once across projections and merge eligible slices before commit.
	 * @param array<string|int, array<string, scalar>> $keys
	 * @return iterable<array-key, array{members: list<Record>, coverage: RelationCoverage}>
	 */
	public static function verify(RelationInterface $relation, array $keys, Attempt $attempt, RecordStore $store): iterable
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
				$result = $observed[$identity] ?? null;
				if ($result === null) {
					yield $identity => ['members' => [], 'coverage' => RelationCoverage::Unknown];

					continue;
				}
				foreach ($result['slices'] as ['slice' => $slice, 'members' => $members, 'coverage' => $coverage]) {
					if (! $slice->getCollection()->hasPrimaryKey()) {
						continue;
					}
					foreach ($members as $record) {
						$store->ingest($record->collection, $record->getFields(), $record);
					}
					$store->reconcileRead($slice, $coverage, $members);
				}

				yield $identity => ['members' => $result['members'], 'coverage' => $result['coverage']];
			}
		}
	}

	public static function plan(
		RelationInterface $relation,
		RelationMutation $mutation,
		RecordStore $recordStore,
		Attempt $attempt,
		?ServiceResolverInterface $services = null,
	): void {
		$planner = RelationMetadataResolver::plannerFor($relation, $services)
			?? throw new RuntimeException(sprintf(
				"Relation '%s.%s' (%s) is read-only or has no configured planner.",
				$relation->getRelationPath()->getSource()->getName(),
				$relation->getName(),
				$relation::class,
			));

		Planning::relation($planner, $relation, $mutation, $recordStore, $attempt);
	}
}
