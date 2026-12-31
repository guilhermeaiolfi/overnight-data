<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\Planning\RelationPlannerInterface;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Record\Record;
use ON\Data\Record\RecordIndexInterface;
use ON\Data\Record\RecordStore;
use ON\Database\Query\SelectBuilder;

final class Planning extends FlushScope
{
	private ?RelationMutationInterface $mutation = null;
	private ?RelationLink $link = null;
	private ?RecordIndexInterface $records = null;

	/** @internal Run a relation planner with the same scoped capabilities as a planning hook. */
	public static function relation(
		RelationPlannerInterface $planner,
		RelationInterface $relation,
		RelationMutationInterface $mutation,
		RecordIndexInterface $records,
		Attempt $attempt,
	): void {
		$scope = new self($attempt);
		$scope->records = $records;
		$scope->mutation = $mutation;

		try {
			$planner->plan($relation, $mutation, $scope);
		} finally {
			$scope->expire();
			$scope->records = null;
			$scope->mutation = null;
		}
	}

	public function getRecords(): RecordIndexInterface
	{
		$attempt = $this->active();

		return $this->records ?? $attempt->getStore() ?? new RecordStore();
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
		$intent = $this->mutation;
		if (! $intent instanceof RelationReplace || $intent->submissionPhase === null) {
			return true;
		}
		// A later replacement needs its own link after the intervening writes.
		if ($command->kind !== ChangeOperation::Create) {
			return false;
		}
		foreach ($this->active()->plan->getSubmittedMutations($command) as $item) {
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

	/** Plan one retained target of a replacement, including any merged writes. */
	public function link(Record $target, Closure $plan): mixed
	{
		$this->active();
		$replace = $this->mutation;
		if (! $replace instanceof RelationReplace || $this->link !== null) {
			throw new LogicException('A target can only be planned within a replacement.');
		}
		$this->link = new RelationLink($replace->owner, $replace->relation, $target, $replace->origin);

		try {
			return $plan($this->link);
		} finally {
			$this->link = null;
		}
	}

	public function reuseUnlink(Record $owner, string $name, Record $target): ?Command
	{
		$command = $this->active()->unlinkCommandFor($owner, $name, $target);

		return $this->bind($command);
	}

	public function unlink(Command $command, Record $owner, string $name, Record $target): void
	{
		$unlink = $this->mutation instanceof RelationUnlink ? $this->mutation
			: new RelationUnlink($owner, $name, $target, $this->mutation?->getOrigin() ?? Origin::Inferred);
		$this->active()->addUnlinkCommand($command, $unlink);
		$this->bind($command);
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
		if ($command !== null && $this->mutation !== null) {
			$attempt = $this->active();
			$attempt->plan->bind($command, $this->mutation, $this->link ?? $attempt->getUnlink($command));
		}

		return $command;
	}

	public function replacePrimaryCommand(ChangeSet $source, Command $replacement): void
	{
		$this->active()->replacePrimaryCommand($source, $replacement);
		$this->reportProgress();
		$this->bind($replacement);
	}
}
