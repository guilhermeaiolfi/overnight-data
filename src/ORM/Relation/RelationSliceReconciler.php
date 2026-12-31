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
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;

/**
 * Reconciles observed relation bindings into navigable RecordStore key slices.
 *
 * @internal
 */
final class RelationSliceReconciler
{
	/**
	 * Reconcile observed per-step relation slices into a RecordStore.
	 *
	 * @param ?Closure(CollectionInterface): CollectionInterface $bindCollection
	 */
	public static function reconcile(
		RelationInterface $relation,
		RelationBinding $binding,
		RecordStore $store,
		?Record $owner = null,
		?Closure $bindCollection = null,
	): void {
		$steps = $binding->getSteps();
		if ($steps === [] && $owner !== null) {
			$steps = [[
				'step' => 0,
				'owner' => $owner,
				'members' => $binding->getMembers(),
				'coverage' => $binding->getCoverage(),
			]];
		}
		foreach ($steps as ['step' => $step, 'owner' => $stepOwner, 'members' => $members, 'coverage' => $coverage]) {
			if ($coverage === RelationCoverage::Unknown) {
				continue;
			}
			$link = self::sliceLink($relation, $step);
			if ($link === null) {
				continue;
			}
			$left = $link->keys->getLeftFields();
			$tuple = $store->getCurrent($stepOwner)->getScalarTuple($left) ?? $stepOwner->getScalarTuple($left);
			if ($tuple === null) {
				continue;
			}
			$bindCollection?->__invoke($link->target);
			$store->reconcileRead(
				new RecordSlice($link->target, $link->keys->getRightFields(), $tuple),
				$coverage,
				$members,
			);
		}
	}

	/** Structural target-side link for one step when its loader guarantees key-based membership. */
	private static function sliceLink(RelationInterface $relation, int $step): ?RelationSchema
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
}
