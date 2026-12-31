<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use function array_combine;
use function array_diff;
use function array_keys;
use function array_values;
use function count;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\Loader\LoaderResolver;
use ON\Data\Query\Relation\Loader\MatchesByKeyInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use function spl_object_id;

/** Exposes inverse deltas to hooks and to the commands that perform the write. */
final class KnownInverses
{
	/** @param list<ChangeSet> $changes @param list<Command> $commands */
	public static function observe(
		array $changes,
		array $commands,
		RecordStore $recordStore,
		Attempt $attempt,
		?HookRegistry $hooks,
	): void {
		$sources = [];
		$explicit = [];
		foreach ($changes as $change) {
			$owner = $change->getRecord();
			if ($owner === null) {
				continue;
			}
			foreach ($change->getRelations() as $delta) {
				$sources[spl_object_id($delta)] = $owner;
				$explicit[$owner->getIdentity()][$delta->relation][] = $delta;
			}
		}

		$observations = [];
		$links = [];
		foreach ($commands as $command) {
			foreach ($command->getRealizedItems() as $delta) {
				$owner = $sources[spl_object_id($delta)] ?? null;
				if ($owner === null) {
					continue;
				}
				$relation = $owner->collection->getRelation($delta->relation);
				$side = self::eligibleForeignKeySide($relation);
				if ($side === null) {
					continue;
				}
				foreach (self::inverseLinks($relation, $side, $owner, $delta, $command, $recordStore, $attempt) as [$inverse, $name, $action, $target]) {
					$ownerId = $inverse->getIdentity();
					if (self::contains($explicit[$ownerId][$name] ?? [], $action, $target)) {
						continue;
					}
					$change = $observations[$ownerId] ??= ChangeSet::relational($inverse, Origin::Inferred);
					$targetId = $target->getIdentity();
					$link = $links[$ownerId][$name][$action][$targetId] ??= $action === 'link'
						? $change->link($name, $target)
						: $change->unlink($name, $target);
					$command->observes($change, $link);
				}
			}
		}

		foreach ($observations as $change) {
			$change->freeze();
			$collection = $change->getCollection()->getName();
			$attempt->participate($change->getCollection());
			if ($hooks !== null) {
				Planning::dispatch($hooks->handlersFor(PlanHook::Plan, $collection), $change, $attempt);
			}
		}
	}

	private static function inverseLinks(
		RelationInterface $relation,
		ReferenceSide $side,
		Record $owner,
		RelationLink|RelationReplace $delta,
		Command $command,
		RecordStore $recordStore,
		Attempt $attempt,
	): iterable {
		$onOwner = $side === ReferenceSide::SOURCE;
		$keys = RelationTarget::requireFixed($relation)->getKeyPairing();
		$fk = ($onOwner ? $keys : $keys->reverse())->getMap();
		$targetCollection = RelationTarget::requireFixed($relation)->getCollection();
		$parents = $onOwner ? $targetCollection : $owner->collection;
		$children = $onOwner ? $owner->collection : $targetCollection;
		$hasMany = self::matching($parents, $children, ReferenceSide::TARGET, $fk);
		$belongsTo = ! $onOwner
			? self::matching($children, $parents, ReferenceSide::SOURCE, $fk)
			: [];

		if ($onOwner) {
			if ($hasMany === []) {
				return;
			}
			$target = $delta instanceof RelationLink ? $delta->target : ($delta->targets[0] ?? null);
			$old = self::previousOwner($owner, $parents, $fk, $target, $recordStore, $attempt);
			if ($delta instanceof RelationLink && $delta->action === 'unlink') {
				if ($old !== null && $old->getIdentity() !== $target->getIdentity()) {
					return;
				}
				$old = $target;
				$target = null;
			}

			if ($old?->getIdentity() !== $target?->getIdentity()) {
				foreach ($hasMany as $name) {
					if ($old !== null) {
						yield [$old, $name, 'unlink', $owner];
					}
					if ($target !== null) {
						yield [$target, $name, 'link', $owner];
					}
				}
			}

			return;
		}

		$child = $command->getRecord();
		if ($child === null) {
			// Collective replace can only observe members the session already knows about.
			$tuple = $owner->getScalarTuple(array_values($fk));
			if ($delta instanceof RelationReplace && $tuple !== null && $belongsTo !== []) {
				foreach ($recordStore->query(new RecordSlice($children, array_keys($fk), $tuple)) as $member) {
					if (! $member->isIn($delta->targets)) {
						foreach ($belongsTo as $name) {
							yield [$member, $name, 'unlink', $owner];
						}
					}
				}
			}

			return;
		}

		$old = self::previousOwner($child, $parents, $fk, $owner, $recordStore, $attempt);
		if ($delta instanceof RelationLink && $delta->action === 'unlink') {
			if ($old === null || $owner->getIdentity() === $old->getIdentity()) {
				foreach ($belongsTo as $name) {
					yield [$child, $name, 'unlink', $owner];
				}
			}

			return;
		}

		if ($owner->getIdentity() !== $old?->getIdentity()) {
			foreach ($belongsTo as $name) {
				yield [$child, $name, 'link', $owner];
			}
			if ($old !== null) {
				foreach ($hasMany as $name) {
					yield [$old, $name, 'unlink', $child];
				}
			}
		}
	}

	private static function previousOwner(
		Record $child,
		CollectionInterface $parents,
		array $fk,
		?Record $target,
		RecordStore $recordStore,
		Attempt $attempt,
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
		$known = $recordStore->findUnique($parents, $values);
		if ($known !== null) {
			return $known;
		}

		$pk = $parents->hasPrimaryKey() ? $parents->getPrimaryKey() : [];

		return $pk !== [] && count($pk) === count($values) && array_diff($pk, $columns) === []
			? $attempt->reference($parents->getKey($values))
			: null;
	}

	private static function matching(CollectionInterface $owner, CollectionInterface $target, ReferenceSide $side, array $fk): array
	{
		$names = [];
		foreach ($owner->getRelations() as $candidate) {
			if ($candidate instanceof FixedTargetRelationInterface && self::eligibleForeignKeySide($candidate) === $side
				&& $candidate->getCollection() === $target
				&& ($side === ReferenceSide::SOURCE ? $candidate->getKeyPairing() : $candidate->getKeyPairing()->reverse())->getMap() == $fk
			) {
				$names[] = $candidate->getName();
			}
		}

		return $names;
	}

	private static function eligibleForeignKeySide(RelationInterface $relation): ?ReferenceSide
	{
		if ($relation->getWhere() !== []) {
			return null;
		}

		try {
			$loader = LoaderResolver::getLoaderClass($relation);
			$nav = $relation->getRelationPath()->navigationPath();
			if ($loader === null || ! is_a($loader, MatchesByKeyInterface::class, true) || count($nav) !== 1) {
				return null;
			}

			return $nav[0]->referenceSide;
		} catch (RelationLoaderException) {
			// Loader validation belongs to reads. An invalid loader cannot establish an inverse link.
			return null;
		}
	}

	private static function contains(array $deltas, string $action, Record $target): bool
	{
		foreach ($deltas as $delta) {
			if ($delta instanceof RelationLink) {
				if ($delta->action === $action && $target->getIdentity() === $delta->target->getIdentity()) {
					return true;
				}
			} elseif ($target->isIn($delta->targets) === ($action === 'link')) {
				return true;
			}
		}

		return false;
	}
}
