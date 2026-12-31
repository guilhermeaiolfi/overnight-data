<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Relation\Planning\RelationPlannerInterface;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Database\Query\SelectBuilder;

final class Planning
{
	use HookScope;

	private RelationLink|RelationReplace|null $intent = null;
	private ?RecordIndexInterface $records = null;

	/** @internal Run a relation planner with the same scoped capabilities as a planning hook. */
	public static function relation(
		RelationPlannerInterface $planner,
		RelationInterface $relation,
		RelationMutation $mutation,
		RecordIndexInterface $records,
		Attempt $attempt,
	): void {
		$scope = new self($attempt);
		$scope->records = $records;
		$scope->intent = $mutation->source ?? ($mutation->action === 'replace'
			? new RelationReplace($relation->getName(), $mutation->targets)
			: new RelationLink($relation->getName(), $mutation->action, $mutation->targets[0]));

		try {
			$planner->plan($relation, $mutation, $scope);
		} finally {
			$scope->attempt = null;
			$scope->records = null;
			$scope->intent = null;
		}
	}

	public function getRecords(): RecordIndexInterface
	{
		$attempt = $this->active();

		return $this->records ?? $attempt->getStore() ?? new RecordStore();
	}

	public function hasWrites(CollectionInterface $collection): bool
	{
		foreach ($this->active()->getPending() as $command) {
			if ($command->getCollection() === $collection) {
				return true;
			}
		}

		return false;
	}

	public function isCreating(Record $record): bool
	{
		return $this->active()->hasPendingCreate($record);
	}

	/**
	 * @internal
	 * @param list<string> $columns
	 */
	public function ownershipSource(Record $record, array $columns): SelectBuilder
	{
		return $this->active()->ownershipSource($record, $columns);
	}

	/** @param array<string, mixed> $values */
	public function upsert(CollectionInterface $collection, array $values, array $agreements = []): ?Command
	{
		$command = $this->active()->upsert($collection, $values, $agreements);

		return $this->bind($command);
	}

	/** @internal */
	public function canMerge(Command $command): bool
	{
		$this->active();
		if (! $this->intent instanceof RelationReplace || $this->intent->submissionPhase === null) {
			return true;
		}
		// A later replacement needs its own link after the intervening writes.
		if ($command->kind !== ChangeOperation::Create) {
			return false;
		}
		foreach ($command->getRealizedItems() as $item) {
			if ($item instanceof RelationReplace && $item->submissionPhase !== null) {
				return false;
			}
		}

		return true;
	}

	/** @param array<string, mixed> $values */
	public function assign(Command $command, array $values): void
	{
		$this->active();
		foreach ($values as $field => $value) {
			// A newly mapped DTO can hold null until its parent key is generated.
			if ($command->values->getOrigin($field) === Origin::User
				&& ($command->kind !== ChangeOperation::Create || $command->values->get($field) !== null)) {
				$command->requireSame($field, $command->values->get($field));
			}
			$command->values->set($field, $value, Origin::Inferred);
		}
		$this->bind($command);
	}

	public function reuseUnlink(Record $owner, string $name, Record $target): ?Command
	{
		$command = $this->active()->unlinkCommandFor($owner, $name, $target);

		return $this->bind($command);
	}

	public function unlink(Command $command, Record $owner, string $name, Record $target): void
	{
		$this->active()->addUnlinkCommand($command, $owner, $name, $target);
		$this->bind($command);
	}

	/** @internal @param array<string, mixed> $fields */
	public function coverage(CollectionInterface $collection, array $fields, RelationCoverage $coverage): void
	{
		$this->active()->markCoverageOnCommit($collection, array_keys($fields), array_values($fields), $coverage);
	}

	public function primaryCommandFor(Record $record): ?Command
	{
		return $this->active()->primaryCommandFor($record);
	}

	public function addCommand(Command $command): void
	{
		$this->active()->addCommand($command);
		$this->bind($command);
	}

	private function bind(?Command $command): ?Command
	{
		return $this->intent === null ? $command : $command?->realizes($this->intent);
	}

	public function replacePrimaryCommand(ChangeSet $source, Command $replacement): void
	{
		$this->active()->replacePrimaryCommand($source, $replacement);
		$this->bind($replacement);
	}
}
