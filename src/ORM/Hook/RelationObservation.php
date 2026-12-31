<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use InvalidArgumentException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;

/** Report related links without submitting another write. Valid for one planned mutation and command. */
final class RelationObservation
{
	use HookScope;

	private RelationInterface $relation;
	private ?Record $record;

	/** @var list<array{Record, RelationLink}> */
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
		return $this->active()->reference($key);
	}

	public function observe(Record $owner, RelationLink $link): void
	{
		$this->active();
		$path = $owner->collection->getRelation($link->relation)?->getRelationPath()
			?? throw new InvalidArgumentException("Unknown observed relation '{$link->relation}'.");
		if ($path->destination !== $link->target->collection) {
			throw new InvalidArgumentException("Observation target does not belong to relation '{$link->relation}'.");
		}
		if ($link->occurrence !== null && ($link->action !== 'unlink' || ! in_array($link->occurrence->collection, $path->membershipCollections(), true))) {
			throw new InvalidArgumentException("Invalid membership observation for '{$link->relation}'.");
		}
		$this->links[] = [$owner, $link];
	}

	/**
	 * @internal Group a round's observations by owner while retaining every contributing command.
	 * @param list<ChangeSet> $changes
	 * @param list<Command> $commands
	 * @return list<ChangeSet>
	 */
	public static function collect(array $changes, array $commands, Attempt $attempt, HookRegistry $hooks): array
	{
		$explicit = [];
		$replacements = [];
		foreach ($changes as $change) {
			$id = $change->getRecord()?->getIdentity();
			if ($id === null) {
				continue;
			}
			foreach ($change->getRelations() as $delta) {
				if ($delta instanceof RelationLink) {
					$explicit[$id][$delta->getIdentity()] = true;
				} else {
					$replacements[$id][$delta->relation][] = $delta;
				}
			}
		}

		$observations = [];
		$links = [];
		foreach ($commands as $command) {
			foreach ($attempt->plan->getMutations($command) as $mutation) {
				$collection = $mutation->owner->collection;
				if ($mutation->source === null) {
					continue;
				}
				$handlers = $hooks->handlersFor(RelationHook::Planned, $collection->getName());
				if ($handlers === []) {
					continue;
				}
				$scope = new self($attempt);
				$scope->relation = $collection->getRelation($mutation->source->relation);
				$scope->record = $command->getRecord();
				$scope->invoke($handlers, $mutation);
				foreach ($scope->links as [$owner, $link]) {
					$id = $owner->getIdentity();
					$key = $link->getIdentity();
					if (isset($explicit[$id][$key])) {
						continue;
					}
					foreach ($replacements[$id][$link->relation] ?? [] as $replacement) {
						if ($link->target->isIn($replacement->targets) === ($link->action === 'link')) {
							continue 2;
						}
					}
					$change = $observations[$id] ??= ChangeSet::relational($owner, Origin::Inferred);
					$item = $links[$id][$key] ??= $link->action === 'link'
						? $change->link($link->relation, $link->target)
						: $change->unlink($link->relation, $link->target, occurrence: $link->occurrence);
					$command->observes($change, $item);
				}
			}
		}

		return array_values($observations);
	}
}
