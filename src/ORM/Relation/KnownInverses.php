<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use function array_combine;
use function array_diff;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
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
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\Record;
use function spl_object_id;

/** Expõe os deltas inversos nos hooks e nos comandos que realizam a escrita. */
final class KnownInverses
{
	/** @param list<ChangeSet> $changes @param list<Command> $commands */
	public static function observe(
		array $changes,
		array $commands,
		Attempt $attempt,
		?HookRegistry $hooks,
	): void {
		$sources = [];
		$explicit = [];
		foreach ($changes as $change) {
			$owner = $change->record();
			if ($owner === null) {
				continue;
			}
			$owner = $attempt->canonical($owner);
			foreach ($change->relations() as $delta) {
				$sources[spl_object_id($delta)] = $owner;
				$explicit[spl_object_id($owner)][$delta->relation][] = $delta;
			}
		}

		$observations = [];
		$links = [];
		foreach ($commands as $command) {
			foreach ($command->realizedItems() as $delta) {
				$owner = $sources[spl_object_id($delta)] ?? null;
				if ($owner === null) {
					continue;
				}
				$relation = $owner->collection->getRelation($delta->relation);
				$onOwner = self::eligibleForeignKeySide($relation);
				if ($onOwner === null) {
					continue;
				}
				foreach (self::inverseLinks($relation, $onOwner, $owner, $delta, $command, $attempt) as [$inverse, $name, $action, $target]) {
					$ownerId = spl_object_id($inverse);
					if (self::contains($explicit[$ownerId][$name] ?? [], $action, $target, $attempt)) {
						continue;
					}
					$change = $observations[$ownerId] ??= ChangeSet::relational($inverse, Origin::Inferred);
					$targetId = spl_object_id($target);
					$link = $links[$ownerId][$name][$action][$targetId] ??= $action === 'link'
						? $change->link($name, $target)
						: $change->unlink($name, $target);
					$command->observes($change, $link);
				}
			}
		}

		foreach ($observations as $change) {
			$change->freeze();
			$collection = $change->collection()->getName();
			$attempt->participate($change->collection());
			if ($hooks !== null) {
				Planning::dispatch($hooks->handlersFor(PlanHook::Plan, $collection), $change, $attempt);
			}
		}
	}

	private static function inverseLinks(
		RelationInterface $relation,
		bool $onOwner,
		Record $owner,
		RelationLink|RelationReplace $delta,
		Command $command,
		Attempt $attempt,
	): iterable {
		$fk = foreignKeyFieldMap($relation, $onOwner);
		$targetCollection = RelationTarget::requireFixed($relation)->getCollection();
		$parents = $onOwner ? $targetCollection : $owner->collection;
		$children = $onOwner ? $owner->collection : $targetCollection;
		$hasMany = self::matching($parents, $children, false, $fk);
		$belongsTo = ! $onOwner
			? self::matching($children, $parents, true, $fk)
			: [];

		if ($onOwner) {
			if ($hasMany === []) {
				return;
			}
			$target = $delta instanceof RelationLink ? $delta->target : ($delta->targets[0] ?? null);
			if ($target !== null) {
				$target = $attempt->canonical($target);
			}
			$old = self::previousOwner($owner, $parents, $fk, $target, $attempt);
			if ($delta instanceof RelationLink && $delta->action === 'unlink') {
				if ($old !== null && $old !== $target) {
					return;
				}
				$old = $target;
				$target = null;
			}

			if ($old !== $target) {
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

		$child = $command->record();
		if ($child === null) {
			// Replace coletivo só permite observar membros que a sessão já conhece.
			$tuple = extractKeyTuple(array_values($fk), $attempt->fields($owner));
			if ($delta instanceof RelationReplace && $tuple !== null && $belongsTo !== []) {
				$keptTargets = array_map($attempt->canonical(...), $delta->targets);
				foreach ($attempt->findBy($children, array_keys($fk), $tuple) as $member) {
					if (! in_array($member, $keptTargets, true)) {
						foreach ($belongsTo as $name) {
							yield [$member, $name, 'unlink', $owner];
						}
					}
				}
			}

			return;
		}
		$child = $attempt->canonical($child);

		$old = self::previousOwner($child, $parents, $fk, $owner, $attempt);
		if ($delta instanceof RelationLink && $delta->action === 'unlink') {
			if ($old === null || $old === $owner) {
				foreach ($belongsTo as $name) {
					yield [$child, $name, 'unlink', $owner];
				}
			}

			return;
		}

		if ($old !== $owner) {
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
		Attempt $attempt,
	): ?Record {
		$tuple = extractKeyTuple(array_keys($fk), $attempt->fields($child));
		if ($tuple === null) {
			return null;
		}
		$columns = array_values($fk);
		if ($target !== null && extractKeyTuple($columns, $attempt->fields($target)) === $tuple) {
			return $target;
		}

		$values = array_combine($columns, $tuple);
		$known = $attempt->findMatchingUnique($parents, $values);
		if ($known !== null) {
			return $known;
		}

		$pk = $parents->hasPrimaryKey() ? $parents->getPrimaryKey() : [];

		return $pk !== [] && count($pk) === count($values) && array_diff($pk, $columns) === []
			? $attempt->reference($parents->getKey($values))
			: null;
	}

	private static function matching(CollectionInterface $owner, CollectionInterface $target, bool $onOwner, array $fk): array
	{
		$names = [];
		foreach ($owner->getRelations() as $candidate) {
			if ($candidate instanceof FixedTargetRelationInterface && self::eligibleForeignKeySide($candidate) === $onOwner
				&& $candidate->getCollection() === $target
				&& foreignKeyFieldMap($candidate, $onOwner) == $fk
			) {
				$names[] = $candidate->getName();
			}
		}

		return $names;
	}

	private static function eligibleForeignKeySide(RelationInterface $relation): ?bool
	{
		if (! $relation instanceof AbstractRelation || $relation->getWhere() !== []) {
			return null;
		}

		try {
			$loader = LoaderResolver::loaderClass($relation);
			if ($loader === null || ! is_a($loader, MatchesByKeyInterface::class, true) || count($relation->getRelationPath()->navigationPath()) !== 1) {
				return null;
			}

			return $relation->foreignKeyOnOwner();
		} catch (RelationLoaderException) {
			// Loader validation belongs to reads. An invalid loader cannot establish an inverse link.
			return null;
		}
	}

	private static function contains(array $deltas, string $action, Record $target, Attempt $attempt): bool
	{
		foreach ($deltas as $delta) {
			if ($delta instanceof RelationLink) {
				if ($delta->action === $action && $attempt->canonical($delta->target) === $target) {
					return true;
				}
			} elseif (in_array($target, array_map($attempt->canonical(...), $delta->targets), true) === ($action === 'link')) {
				return true;
			}
		}

		return false;
	}
}
