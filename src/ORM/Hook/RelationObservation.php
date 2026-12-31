<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use InvalidArgumentException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\KnownInverses;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;

/** Report related links without submitting another write. Valid for one planned mutation and command. */
final class RelationObservation extends FlushScope
{
	private RelationInterface $relation;
	private ?Record $record;

	/** @var list<RelationLink|RelationUnlink> */
	private array $links = [];

	public function getRelation(): RelationInterface
	{
		$this->active();

		return $this->relation;
	}

	/** The command target, or null for a collective write. */
	public function getRecord(): ?Record
	{
		$this->active();

		return $this->record;
	}

	public function getRecords(): RecordIndexInterface
	{
		return $this->active()->getStore() ?? new RecordStore();
	}

	/** Get a reference shared within this attempt without loading or publishing a row. */
	public function reference(Key $key): Record
	{
		$attempt = $this->active();

		return $attempt->getStore()?->find($key) ?? $attempt->reference($key);
	}

	public function observe(RelationMutationInterface $link): void
	{
		$this->active();
		if (! $link instanceof RelationLink && ! $link instanceof RelationUnlink) {
			throw new InvalidArgumentException('Only individual links and unlinks can be observed.');
		}

		$path = $link->owner->collection->getRelation($link->relation)?->getRelationPath()
			?? throw new InvalidArgumentException("Unknown observed relation '{$link->relation}'.");
		$occurrence = $link instanceof RelationUnlink ? $link->occurrence : null;
		if ($occurrence !== null) {
			$steps = array_filter($path->resultLinks(), static fn ($step) => $step->getParent() === $occurrence->collection);
			if ($steps === []) {
				throw new InvalidArgumentException("Invalid occurrence for '{$link->relation}'.");
			}
		}
		$destination = $path->destination;
		if ($destination === null) {
			$last = array_key_last($path->steps);
			$source = $last === 0 ? $link->owner : $occurrence;
			if ($source === null || $source->collection !== $path->steps[$last]->getParent()) {
				throw new InvalidArgumentException("Missing source for dynamic relation '{$link->relation}'.");
			}
			$destination = $path->resolveStep($last, $this->getCurrent($source)->getFields())->target;
		}
		if ($destination !== $link->target->collection) {
			throw new InvalidArgumentException("Observation target does not belong to relation '{$link->relation}'.");
		}
		$this->links[] = $link;
	}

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
				$scope = new self($attempt);
				$scope->relation = $collection->getRelation($mutation->getRelation());
				$scope->record = $command->getRecord();
				$scope->dispatch($list, $mutation);
				foreach ($scope->links as $link) {
					yield [$command, $link];
				}
			}
		}
	}
}
