<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_diff;
use function array_values;
use function count;
use LogicException;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use function ON\Data\ORM\Relation\zipRelationColumns;
use ON\Data\ORM\Sync\CreatedDto;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\Record\Record;
use WeakMap;

/** @internal Binds synchronized provenance to the initial plan and its replacements for one flush. */
final class NestedCreations
{
	/** @var WeakMap<ChangeSet, non-empty-list<array{owner: ChangeSet, link: RelationLink, keys: array<string, string>}>> */
	private WeakMap $pending;

	/** @var WeakMap<Command, NestedCreation> */
	private WeakMap $commands;

	/** @var WeakMap<RelationLink, ChangeSet> */
	private WeakMap $owners;

	/**
	 * @param list<ChangeSet> $changes
	 * @param array<int, CreatedDto> $discovered
	 */
	public function __construct(array $changes, array $discovered)
	{
		$this->pending = new WeakMap();
		$this->commands = new WeakMap();
		$this->owners = new WeakMap();

		/** @var WeakMap<Record, list<array{owner: ChangeSet, link: RelationLink, keys: array<string, string>}>> $origins */
		$origins = new WeakMap();
		/** @var WeakMap<Record, true> $unsupported */
		$unsupported = new WeakMap();
		foreach ($discovered as $created) {
			$origins[$created->record] = [];
		}
		foreach ($changes as $owner) {
			foreach ($owner->relations() as $delta) {
				if (! $delta instanceof RelationLink) {
					foreach ($delta->targets as $member) {
						$unsupported[$member] = true;
					}

					continue;
				}
				$child = $delta->target;
				if (! isset($origins[$child])) {
					continue;
				}
				$parent = $owner->record();
				$keys = $this->boundIdentityColumns($owner, $delta);
				// The parent must have its own authorization as the root of the write.
				if ($keys === [] || $parent === null || isset($origins[$parent])) {
					$unsupported[$child] = true;

					continue;
				}
				$origins[$child][] = ['owner' => $owner, 'link' => $delta, 'keys' => $keys];
			}
		}
		foreach ($changes as $change) {
			$record = $change->record();
			if ($change->operation !== ChangeOperation::Create || $record === null || isset($unsupported[$record])) {
				continue;
			}
			$links = $origins[$record] ?? [];
			if ($links !== []) {
				$this->pending[$change] = $links;
			}
		}
	}

	public function claim(Command $command): void
	{
		$origins = $this->pending[$command->source] ?? null;
		if ($origins === null) {
			return;
		}
		unset($this->pending[$command->source]);
		$this->commands[$command] = new NestedCreation($origins, $command->authorizedValues());
		foreach ($origins as $origin) {
			$this->owners[$origin['link']] = $origin['owner'];
		}
	}

	public function transfer(Command $previous, Command $replacement): void
	{
		$creation = $this->commands[$previous] ?? null;
		if ($creation === null) {
			return;
		}
		if ($previous->source !== $replacement->source || $previous->target !== $replacement->target
			|| $replacement->kind !== ChangeOperation::Create || $replacement->logicalOperation !== ChangeOperation::Create
		) {
			throw new LogicException('Replacing a nested INSERT must preserve its source, target and operation.');
		}
		unset($this->commands[$previous]);
		$this->commands[$replacement] = $creation;
	}

	public function forCommand(Command $command): ?NestedCreation
	{
		return $this->commands[$command] ?? null;
	}

	public function ownerOf(RelationLink $link): ?ChangeSet
	{
		return $this->owners[$link] ?? null;
	}

	/** @return array<string, string> Child FK column => parent primary key column. */
	private function boundIdentityColumns(ChangeSet $owner, RelationLink $link): array
	{
		$parent = $owner->record();
		if ($link->action !== 'link' || $link->origin !== Origin::Inferred || $parent === null
			|| $parent === $link->target || $owner->operation === ChangeOperation::Delete
		) {
			return [];
		}
		$ownerCollection = $owner->collection();
		$child = $link->target->collection;
		$relation = $ownerCollection->getRelation($link->relation);
		if (! $relation instanceof FixedTargetRelationInterface || $relation->getCollection() !== $child || ! $child->hasPrimaryKey() || $relation->getWhere() !== []) {
			return [];
		}
		$specs = array_values($relation->getForeignKeySpecs());
		if (count($specs) !== 1) {
			return [];
		}
		$spec = $specs[0];
		if ($spec->owningCollection !== $child->getName() || $spec->referencedCollection !== $ownerCollection->getName()
			|| $spec->owningFields !== $relation->getOuterKeys() || $spec->referencedFields !== $relation->getInnerKeys()
		) {
			return [];
		}
		$keys = zipRelationColumns($child, $spec->owningFields, $ownerCollection, $spec->referencedFields);
		$primaryKey = $ownerCollection->getPrimaryKeyColumns();

		return count($keys) === count($primaryKey) && array_diff($primaryKey, $keys) === [] ? $keys : [];
	}
}
