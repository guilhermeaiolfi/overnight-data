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
use ON\Data\ORM\Relation\RelationNavigator;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;

/** Notify the other side of a planned, key-based relationship change without loading rows. */
final class InverseRelations extends Behavior implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$edges = [];
		foreach ($collection->getRelations() as $relation) {
			$edge = self::edge($relation);
			if ($edge !== null) {
				$edges[$relation->getName()] = $edge;
			}
		}
		if ($edges === []) {
			return;
		}

		// Resolve inverse names once for each relation actually written in this attempt.
		$matches = [];
		$hooks->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope) use ($edges, &$matches): void {
			$name = $mutation->getRelation();
			if (isset($edges[$name])) {
				self::observe($mutation, $scope, $edges[$name], $matches);
			}
		});
	}

	private static function observe(
		RelationMutationInterface $mutation,
		RelationObservation $scope,
		RelationSchema $edge,
		array &$matches,
	): void {
		$owner = $scope->getCurrent($mutation->getOwner());
		$onOwner = $edge->referenceSide === ReferenceSide::SOURCE;
		$fk = ($onOwner ? $edge->keys : $edge->keys->reverse())->getMap();
		$parents = $onOwner ? $edge->target : $edge->source;
		$children = $onOwner ? $edge->source : $edge->target;
		$relation = $mutation->getRelation();
		$onParent = $matches[$relation]['parent'] ??= self::matching($parents, $children, ReferenceSide::TARGET, $fk);

		if ($onOwner) {
			if ($onParent === []) {
				return;
			}
			$target = $mutation instanceof RelationReplace ? null : $scope->getCurrent($mutation->getTargets()[0]);
			$old = self::previousOwner($owner, $parents, $fk, $target, $scope);
			if ($mutation instanceof RelationUnlink) {
				if ($old !== null && $old->getIdentity() !== $target->getIdentity()) {
					return;
				}
				$old = $target;
				$target = null;
			}

			if ($old?->getIdentity() !== $target?->getIdentity()) {
				foreach ($onParent as $name) {
					if ($old !== null) {
						$scope->observe(new RelationUnlink($old, $name, $owner));
					}
					if ($target !== null) {
						$scope->observe(new RelationLink($target, $name, $owner));
					}
				}
			}

			return;
		}

		$onChild = $matches[$relation]['child'] ??= self::matching($children, $parents, ReferenceSide::SOURCE, $fk);
		if ($mutation instanceof RelationReplace) {
			// Collective removals can identify only members already known to the session.
			$tuple = $owner->getScalarTuple(array_values($fk));
			if ($tuple !== null && $onChild !== []) {
				foreach ($scope->getRecords()->query(new RecordSlice($children, array_keys($fk), $tuple)) as $member) {
					if (! $member->isIn($mutation->targets)) {
						foreach ($onChild as $name) {
							$scope->observe(new RelationUnlink($member, $name, $owner));
						}
					}
				}
			}

			return;
		}

		$child = $scope->getCurrent($mutation->getTargets()[0]);
		$old = self::previousOwner($child, $parents, $fk, $owner, $scope);
		if ($mutation instanceof RelationUnlink) {
			if ($old === null || $owner->getIdentity() === $old->getIdentity()) {
				foreach ($onChild as $name) {
					$scope->observe(new RelationUnlink($child, $name, $owner));
				}
			}

			return;
		}

		if ($owner->getIdentity() !== $old?->getIdentity()) {
			foreach ($onChild as $name) {
				$scope->observe(new RelationLink($child, $name, $owner));
			}
			if ($old !== null) {
				foreach ($onParent as $name) {
					$scope->observe(new RelationUnlink($old, $name, $child));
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
