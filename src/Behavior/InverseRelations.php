<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Relation\RelationNavigator;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;

/** Notify the other side of a planned, key-based relationship change without loading rows. */
final class InverseRelations extends Behavior implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$hooks->on(RelationHook::Planned, $this->observe(...));
	}

	private function observe(RelationMutation $mutation, RelationObservation $scope): void
	{
		$edge = self::edge($scope->getRelation());
		if ($edge === null) {
			return;
		}

		$owner = $mutation->owner;
		$onOwner = $edge->referenceSide === ReferenceSide::SOURCE;
		$fk = ($onOwner ? $edge->keys : $edge->keys->reverse())->getMap();
		$parents = $onOwner ? $edge->target : $edge->source;
		$children = $onOwner ? $edge->source : $edge->target;
		$onParent = self::matching($parents, $children, ReferenceSide::TARGET, $fk);

		if ($onOwner) {
			if ($onParent === []) {
				return;
			}
			$target = $mutation->targets[0] ?? null;
			$old = self::previousOwner($owner, $parents, $fk, $target, $scope);
			if ($mutation->action === 'unlink') {
				if ($old !== null && $old->getIdentity() !== $target->getIdentity()) {
					return;
				}
				$old = $target;
				$target = null;
			}

			if ($old?->getIdentity() !== $target?->getIdentity()) {
				foreach ($onParent as $name) {
					if ($old !== null) {
						$scope->observe($old, new RelationLink($name, 'unlink', $owner));
					}
					if ($target !== null) {
						$scope->observe($target, new RelationLink($name, 'link', $owner));
					}
				}
			}

			return;
		}

		$onChild = self::matching($children, $parents, ReferenceSide::SOURCE, $fk);
		$child = $scope->getRecord();
		if ($child === null) {
			// Collective removals can identify only members already known to the session.
			$tuple = $owner->getScalarTuple(array_values($fk));
			if ($mutation->action === 'replace' && $tuple !== null && $onChild !== []) {
				foreach ($scope->getRecords()->query(new RecordSlice($children, array_keys($fk), $tuple)) as $member) {
					if (! $member->isIn($mutation->targets)) {
						foreach ($onChild as $name) {
							$scope->observe($member, new RelationLink($name, 'unlink', $owner));
						}
					}
				}
			}

			return;
		}

		$old = self::previousOwner($child, $parents, $fk, $owner, $scope);
		if ($mutation->action === 'unlink') {
			if ($old === null || $owner->getIdentity() === $old->getIdentity()) {
				foreach ($onChild as $name) {
					$scope->observe($child, new RelationLink($name, 'unlink', $owner));
				}
			}

			return;
		}

		if ($owner->getIdentity() !== $old?->getIdentity()) {
			foreach ($onChild as $name) {
				$scope->observe($child, new RelationLink($name, 'link', $owner));
			}
			if ($old !== null) {
				foreach ($onParent as $name) {
					$scope->observe($old, new RelationLink($name, 'unlink', $child));
				}
			}
		}
	}

	private static function previousOwner(
		Record $child,
		CollectionInterface $parents,
		array $fk,
		?Record $target,
		RelationObservation $scope,
	): ?Record {
		$tuple = $child->getScalarTuple(array_keys($fk));
		if ($tuple === null) {
			return null;
		}
		$columns = array_values($fk);
		if ($target?->getScalarTuple($columns) === $tuple) {
			return $target;
		}

		$values = array_combine($columns, $tuple);
		$known = $scope->getRecords()->findUnique($parents, $values);
		if ($known !== null) {
			return $known;
		}

		$pk = $parents->hasPrimaryKey() ? $parents->getPrimaryKey() : [];

		return $pk !== [] && count($pk) === count($values) && array_diff($pk, $columns) === []
			? $scope->reference($parents->getKey($values))
			: null;
	}

	/** @return list<string> */
	private static function matching(CollectionInterface $owner, CollectionInterface $target, ReferenceSide $side, array $fk): array
	{
		$names = [];
		foreach ($owner->getRelations() as $candidate) {
			$edge = self::edge($candidate);
			if ($edge?->referenceSide === $side && $edge->target === $target
				&& ($side === ReferenceSide::SOURCE ? $edge->keys : $edge->keys->reverse())->getMap() == $fk
			) {
				$names[] = $candidate->getName();
			}
		}

		return $names;
	}

	private static function edge(RelationInterface $relation): ?RelationSchema
	{
		try {
			$path = RelationNavigator::keyNavigationPath($relation);

			return count($path) === 1 ? $path[0] : null;
		} catch (RelationLoaderException) {
			// Loader validation belongs to reads. An invalid loader cannot establish an inverse link.
			return null;
		}
	}
}
