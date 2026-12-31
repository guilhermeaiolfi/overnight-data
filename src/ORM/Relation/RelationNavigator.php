<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordNavigatorInterface;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use RuntimeException;

/** Navigates relation membership in a RecordIndexInterface and reconciles navigable key-slice links. */
final class RelationNavigator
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

		return $recordStore->followPath($owner, self::keyNavigationPath($relation));
	}

	/**
	 * Translate observed per-step relation slices into validated RecordSlice entries
	 * before mutating RecordStore.
	 *
	 * @param ?Closure(CollectionInterface): CollectionInterface $bindCollection
	 * @param array<int|string, Record> $batchByIdentity
	 * @return list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}>
	 */
	public static function collectSlices(
		RelationInterface $relation,
		RelationBinding $binding,
		RecordStore $store,
		?Record $owner = null,
		?Closure $bindCollection = null,
		array $batchByIdentity = [],
	): array {
		$steps = $binding->getSteps();
		if ($steps === [] && $owner !== null) {
			$steps = [[
				'step' => 0,
				'owner' => $owner,
				'members' => $binding->getMembers(),
				'coverage' => $binding->getCoverage(),
			]];
		}
		$slices = [];
		foreach ($steps as ['step' => $step, 'owner' => $stepOwner, 'members' => $members, 'coverage' => $coverage]) {
			if ($coverage === RelationCoverage::Unknown) {
				continue;
			}
			$link = self::sliceLink($relation, $step);
			if ($link === null) {
				continue;
			}
			$left = $link->keys->getLeftFields();
			$tuple = ($batchByIdentity[$stepOwner->getIdentity()] ?? null)?->getScalarTuple($left)
				?? $stepOwner->getScalarTuple($left)
				?? $store->getCurrent($stepOwner)->getScalarTuple($left);
			if ($tuple === null) {
				continue;
			}
			$bindCollection?->__invoke($link->target);
			$slices[] = [
				'slice' => new RecordSlice($link->target, $link->keys->getRightFields(), $tuple),
				'coverage' => $coverage,
				'members' => $members,
			];
		}

		return $slices;
	}

	/**
	 * Reconcile observed per-step relation slices into a RecordStore.
	 *
	 * @param ?Closure(CollectionInterface): CollectionInterface $bindCollection
	 */
	public static function reconcileBinding(
		RelationInterface $relation,
		RelationBinding $binding,
		RecordStore $store,
		?Record $owner = null,
		?Closure $bindCollection = null,
	): void {
		foreach (self::collectSlices($relation, $binding, $store, $owner, $bindCollection) as ['slice' => $slice, 'coverage' => $coverage, 'members' => $members]) {
			$store->reconcileRead($slice, $coverage, $members);
		}
	}

	/** Structural target-side link for one step when its loader guarantees key-based membership. */
	public static function sliceLink(RelationInterface $relation, int $step): ?RelationSchema
	{
		$path = $relation->getRelationPath();
		$nav = $path->navigationPath();
		$link = $nav[$step] ?? null;
		if ($link === null || $link->referenceSide !== ReferenceSide::TARGET || ! $link->target->hasPrimaryKey()) {
			return null;
		}
		$loader = LoaderResolver::getLoaderClass($path->steps[$step]);

		return $loader !== null && is_a($loader, MatchesByKeyInterface::class, true) ? $link : null;
	}

	/**
	 * Structural links whose membership can be derived from and written back to RecordStore key slices.
	 *
	 * @return list<RelationSchema>
	 */
	public static function keyNavigationPath(RelationInterface $relation): array
	{
		$path = $relation->getRelationPath();
		$nav = $path->navigationPath();
		if ($nav === []) {
			return [];
		}
		foreach ($path->steps as $step) {
			$loader = LoaderResolver::getLoaderClass($step);
			if ($loader === null || ! is_a($loader, MatchesByKeyInterface::class, true)) {
				return [];
			}
		}

		return $nav;
	}
}
