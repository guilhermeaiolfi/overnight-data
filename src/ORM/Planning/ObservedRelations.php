<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use ArrayObject;
use ON\Data\Hook\HookDispatcher;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Relation\KnownInverses;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Record\KeyTuple;

/** @internal Collect inferred changes from the planned mutations of one round. */
final class ObservedRelations
{
	/**
	 * @internal Group observations by owner while retaining every contributing command.
	 * @param list<ChangeSet> $changes
	 * @param list<Command> $commands
	 * @return list<ChangeSet>
	 */
	public static function collect(array $changes, array $commands, Attempt $attempt, HookRegistry $hooks): array
	{
		$observations = [];
		$links = [];
		foreach (self::reports($commands, $attempt, $hooks) as [$command, $link]) {
			$explicit ??= self::submitted($changes);
			$id = $link->owner->getIdentity();
			$key = KeyTuple::encode([$link->relation, $link instanceof RelationLink, $link->target->getIdentity()]);
			$occurrence = $link instanceof RelationUnlink ? $link->occurrence?->getIdentity() : null;
			$submitted = $explicit[$id][$key] ?? [];
			if ($submitted && ($occurrence === null || isset($submitted['']) || isset($submitted[$occurrence]))) {
				continue;
			}
			foreach ($explicit[$id]['replacements'][$link->relation] ?? [] as $replacement) {
				if ($link->target->isIn($replacement->targets) === ($link instanceof RelationLink)) {
					continue 2;
				}
			}
			$change = $observations[$id] ??= ChangeSet::relational($link->owner, Origin::Inferred);
			$item = $links[$id][$key][$occurrence ?? ''] ??= $link instanceof RelationLink
				? $change->link($link->relation, $link->target)
				: $change->unlink($link->relation, $link->target, occurrence: $link->occurrence);
			$command->observes($change, $item);
		}

		return array_values($observations);
	}

	private static function submitted(array $changes): array
	{
		$explicit = [];
		foreach ($changes as $change) {
			foreach ($change->getRelations() as $delta) {
				$id = $delta->getOwner()->getIdentity();
				if ($delta instanceof RelationReplace) {
					$explicit[$id]['replacements'][$delta->relation][] = $delta;
				} else {
					$key = KeyTuple::encode([$delta->relation, $delta instanceof RelationLink, $delta->target->getIdentity()]);
					$occurrence = $delta instanceof RelationUnlink ? $delta->occurrence?->getIdentity() : null;
					$explicit[$id][$key][$occurrence ?? ''] = true;
				}
			}
		}

		return $explicit;
	}

	/** @return iterable<array{Command, RelationLink|RelationUnlink}> */
	private static function reports(array $commands, Attempt $attempt, HookRegistry $hooks): iterable
	{
		$handlers = [];
		foreach ($commands as $command) {
			foreach ($attempt->plan->getPlannedMutations($command) as $mutation) {
				$collection = $mutation->getOwner()->collection;
				$name = $collection->getName();
				$list = $handlers[$name] ??= [KnownInverses::observe(...), ...$hooks->handlersFor(RelationHook::Planned, $name)];
				$links = new ArrayObject();
				$relation = $collection->getRelation($mutation->getRelation());
				$scope = new RelationObservation($attempt, $relation, $command->getRecord(), $links);
				HookDispatcher::dispatch($list, $mutation, $scope);
				foreach ($links as $link) {
					yield [$command, $link];
				}
			}
		}
	}
}
