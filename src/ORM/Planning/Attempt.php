<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_diff_key;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_reverse;
use function array_slice;
use Closure;
use function count;
use DateTimeImmutable;
use function is_int;
use function is_string;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Persistence\SessionAccess;
use ON\Data\ORM\Relation\KnownInverses;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Relation\RelationDispatcher;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Record\ValueRef;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\ValueComparison;
use ON\Database\Query\SelectBuilder;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use function usort;

/**
 * Disposable state for a single flush() attempt. Everything here is discarded on rollback
 * without tainting durable Session state.
 *
 * Minimal responsibilities (relation-agnostic — no M2M, FK, or join knowledge):
 * - Fixed instant per attempt: getNow().
 * - Cooperative hook control at the current point: isStalled() and reportProgress().
 * - Local planning: primaryCommandFor() inspects the primary command and addCommand() registers new ones.
 * - Scheduling additional work in ExecutionHook::After: schedule(ChangeSet) (freezes on schedule).
 * - Provisional state and inverse observations derived while executing the attempt.
 */
final class Attempt
{
	/** @var ?Closure(Record, string, bool &$found): mixed */
	private ?Closure $readObservedField = null;

	/** @var list<ChangeSet> */
	private array $scheduled = [];

	/** @var array<int, Command> */
	private array $primaryCommands = [];

	private ?Command $planningPrimary = null;

	private ?RecordStore $references = null;

	/** @var array<int, int> CREATEs per Record identity in the open round. */
	private array $pendingCreates = [];

	/** @var list<Command> */
	private array $commands = [];

	private int $nextCommand = 0;

	private ?ServiceResolverInterface $planningServices = null;

	/** @var list<Outcome> */
	private array $outcomes = [];

	/** @var array<int, array{Record, string, Record}> Links removed per command. */
	private array $unlinkCommands = [];

	/** @var array<int, array<string, array<int, Command>>> */
	private array $unlinksByEndpoint = [];

	public function addUnlinkCommand(Command $command, Record $owner, string $name, Record $target): void
	{
		$this->addCommand($command);
		$this->unlinkCommands[spl_object_id($command)] = [$owner, $name, $target];
		$this->unlinksByEndpoint[spl_object_id($owner)][$name][spl_object_id($target)] = $command;
	}

	public function unlinkCommandFor(Record $owner, string $name, Record $target): ?Command
	{
		$command = $this->unlinksByEndpoint[spl_object_id($owner)][$name][spl_object_id($target)] ?? null;

		return $command !== null && ! $command->isFrozen() ? $command : null;
	}

	/** @return array<int, array<string, array<int, true>>> Used during post-commit reconciliation. */
	public function appliedUnlinks(): array
	{
		$removed = [];
		foreach ($this->outcomes as $outcome) {
			$link = $this->unlinkCommands[spl_object_id($outcome->command)] ?? null;
			if ($link !== null && $outcome->applied()) {
				[$owner, $name, $target] = $link;
				$removed[spl_object_id($owner)][$name][spl_object_id($target)] = true;
			}
		}

		return $removed;
	}

	/** @var list<array{collection: CollectionInterface, columns: list<string>, values: list<mixed>, coverage: RelationCoverage}> */
	private array $coverageOnCommit = [];

	/** @var array<int, bool> ChangeSet object IDs whose strategy has already been replaced. */
	private array $replacedStrategies = [];

	/** @var array<string, bool> Collections participating in this attempt. */
	private array $participatingCollections = [];

	private bool $stalled = false;
	private int $progressVersion = 0;

	private array $plannedRelations = [];

	private ?NestedCreations $nestedCreations = null;

	/** @internal */
	public function nestedCreationFor(Command $command): ?NestedCreation
	{
		return $this->nestedCreations?->forCommand($command);
	}

	/** @internal */
	public function nestedOwnerFor(RelationLink $link): ?ChangeSet
	{
		return $this->nestedCreations?->ownerOf($link);
	}

	public function checkRelations(?SessionAccess $access): void
	{
		$access?->relations($this->plannedRelations, $this);
		$this->plannedRelations = [];
	}

	/** @param ?Closure(CollectionInterface): CollectionInterface $bindCollection */
	public function __construct(
		private readonly DateTimeImmutable $now,
		public readonly ?RecordStore $recordStore = null,
		private readonly ?SessionAccess $access = null,
		private readonly ?Closure $bindCollection = null,
	) {
	}

	/**
	 * @internal Builds the identity-anchored source for a relationship ownership guard.
	 * @param list<string> $columns
	 */
	public function ownershipSource(Record $record, array $columns): SelectBuilder
	{
		return $this->access?->ownershipSource($record, $columns)
			?? throw new LogicException('A session is required to verify current relationship ownership.');
	}

	/** @internal Obtain a reference by key without publishing it into the session. */
	public function reference(Key $key): Record
	{
		return ($this->references ??= new RecordStore())->identify($key);
	}

	/**
	 * Record a coverage mark to publish into RecordStore only after COMMIT.
	 *
	 * @param list<string> $columns
	 * @param list<mixed> $values
	 */
	public function markCoverageOnCommit(
		CollectionInterface $collection,
		array $columns,
		array $values,
		RelationCoverage $coverage,
	): void {
		$this->coverageOnCommit[] = [
			'collection' => $collection,
			'columns' => $columns,
			'values' => $values,
			'coverage' => $coverage,
		];
	}

	/**
	 * @internal
	 * @return list<array{collection: CollectionInterface, columns: list<string>, values: list<mixed>, coverage: RelationCoverage}>
	 */
	public function pendingCoverageMarks(): array
	{
		return $this->coverageOnCommit;
	}

	/**
	 * Schedule an INSERT for a Record (or reuse a managed/pending Record when a declared unique key matches,
	 * including via ValueRef::equals()). Never merges when no declared unique key matches.
	 *
	 * @param array<string, mixed> $values
	 * @param list<array{0: string, 1: mixed}> $agreements
	 */
	public function upsertInsert(
		CollectionInterface $collection,
		array $values,
		array $agreements = [],
		bool $ignoreIfExists = false,
	): Record {
		return $this->planUpsertInsert($collection, $values, $agreements, $ignoreIfExists)[0];
	}

	/**
	 * Same resolution as upsertInsert(), returning the mutable Command created or coalesced by this call,
	 * or null when an existing record requires no write.
	 *
	 * @param array<string, mixed> $values
	 * @param list<array{0: string, 1: mixed}> $agreements
	 */
	public function upsertInsertCommand(
		CollectionInterface $collection,
		array $values,
		array $agreements = [],
		bool $ignoreIfExists = false,
	): ?Command {
		return $this->planUpsertInsert($collection, $values, $agreements, $ignoreIfExists)[1];
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<array{0: string, 1: mixed}> $agreements
	 * @return array{0: Record, 1: ?Command}
	 */
	private function planUpsertInsert(
		CollectionInterface $collection,
		array $values,
		array $agreements,
		bool $ignoreIfExists,
	): array {
		$this->bindCollection?->__invoke($collection);
		$uniqueKeys = $collection->getUniqueKeys();
		foreach ($uniqueKeys as $uk) {
			$tuple = $this->extractConcreteTuple($uk, $values);
			if ($tuple === null) {
				continue;
			}
			$existing = $this->findProvisionalInsert($collection, $uk, $tuple)
				?? $this->recordStore?->query(new RecordSlice($collection, $uk, $tuple))->getOne();
			if ($existing === null) {
				continue;
			}
			$extra = array_diff_key($values, array_flip($uk));
			if ($extra !== []) {
				$cmd = Command::fromChangeSet(ChangeSet::update($existing)->set($extra));
				foreach ($agreements as [$field, $value]) {
					$cmd->requireSame($field, $value);
				}
				$this->addCommand($cmd);

				return [$existing, $cmd];
			}

			return [$existing, null];
		}

		$pending = $this->findMatchingPendingCreate($collection, $uniqueKeys, $values);
		if ($pending !== null) {
			$this->coalescePendingCreate($collection, $pending, $values, $agreements);

			/** @var Record $pendingRecord */
			$pendingRecord = $pending->getRecord();

			return [$pendingRecord, $pending];
		}

		$record = new Record($collection);
		$cs = ChangeSet::create($record)->set($values);
		$cmd = Command::fromChangeSet($cs);
		if ($ignoreIfExists) {
			$cmd->ignoreIfExists(true);
		}
		foreach ($agreements as [$f, $v]) {
			$cmd->requireSame($f, $v);
		}
		$this->addCommand($cmd);

		return [$record, $cmd];
	}

	/**
	 * @param list<list<string>> $uniqueKeys
	 * @param array<string, mixed> $values
	 */
	private function findMatchingPendingCreate(
		CollectionInterface $collection,
		array $uniqueKeys,
		array $values,
	): ?Command {
		if ($uniqueKeys === []) {
			return null;
		}

		foreach ($this->commands as $pending) {
			if ($pending->isFrozen() || $pending->kind !== ChangeOperation::Create || $pending->getRecord() === null || $pending->getCollection() !== $collection) {
				continue;
			}
			if ($this->matchesAnyUniqueKey($uniqueKeys, $pending->values->getAll(), $values)) {
				return $pending;
			}
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $values
	 * @param list<array{0: string, 1: mixed}> $agreements
	 */
	private function coalescePendingCreate(
		CollectionInterface $collection,
		Command $pending,
		array $values,
		array $agreements,
	): void {
		foreach ($values as $field => $val) {
			if ($pending->values->has($field) && ! $this->valuesMatch($pending->values->get($field), $val)) {
				throw new RuntimeException("Conflicting value for '{$collection->getName()}.{$field}' on coalesced pending insert.");
			}
		}

		// Preserve concrete values, even for self-references.
		foreach ($values as $field => $val) {
			if ($pending->values->has($field)) {
				if ($pending->values->getOrigin($field) === Origin::User) {
					continue;
				}
				$val = $pending->values->get($field);
			}
			$pending->values->set($field, $val, Origin::User);
		}
		foreach ($agreements as [$f, $v]) {
			$pending->requireSame($f, $v);
		}
	}

	/** @param list<string> $columns @param list<int|string> $tuple */
	private function findProvisionalInsert(CollectionInterface $collection, array $columns, array $tuple): ?Record
	{
		foreach (array_reverse($this->outcomes) as $outcome) {
			$command = $outcome->command;
			$record = $command->getRecord();
			if (! $outcome->applied() || $command->kind !== ChangeOperation::Create || $record === null
				|| $command->getCollection() !== $collection || $this->isProvisionallyDeleted($record)) {
				continue;
			}
			$values = [];
			foreach ($columns as $column) {
				$values[$column] = $this->provisionalField($record, $column);
			}
			if ($this->extractConcreteTuple($columns, $values) === $tuple) {
				return $record;
			}
		}

		return null;
	}

	public function participate(CollectionInterface|string $collection): void
	{
		$name = $collection instanceof CollectionInterface ? $collection->getName() : $collection;
		$this->participatingCollections[$name] = true;
	}

	/** @return list<string> */
	public function participatingCollections(): array
	{
		return array_keys($this->participatingCollections);
	}

	/**
	 * Replace the primary Command generated for $source (e.g. SoftDeletes translating Delete -> Update).
	 * Conflicting strategies for the same ChangeSet fail explicitly.
	 */
	public function replacePrimaryCommand(ChangeSet $source, Command $replacement): void
	{
		$this->admitChange($source);
		$this->admitCommand($replacement);
		$srcOid = spl_object_id($source);
		if (isset($this->replacedStrategies[$srcOid])) {
			throw new LogicException(
				"Conflicting planning strategies for ChangeSet on '{$source->getCollection()->getName()}'.",
			);
		}
		if ($replacement->permission !== $source->permission
			|| ($source->permission !== null && $replacement->target !== $source->target)
		) {
			throw new LogicException('A replacement command must preserve a permission and its original target.');
		}
		if ($source->operation !== null && $replacement->logicalOperation !== $source->operation) {
			throw new LogicException(sprintf(
				"Replacement Command on '%s' must preserve logical operation '%s' (got '%s').",
				$source->getCollection()->getName(),
				$source->operation->value,
				$replacement->logicalOperation->value,
			));
		}
		if ($replacement->target === $source->target && $replacement->getCollection() === $source->getCollection()) {
			$replacement->inheritAuthorizedValuesFrom($source);
		}

		$replaced = false;
		foreach ($this->commands as $idx => $existing) {
			if ($existing->source === $source && $existing->target === $source->target) {
				if ($existing->isFrozen()) {
					throw new LogicException('Cannot replace an already frozen Command.');
				}
				$this->nestedCreations?->transfer($existing, $replacement);
				$this->adjustPendingCreates($existing, -1);
				$this->commands[$idx] = $replacement;
				$replaced = true;

				break;
			}
		}

		if (! $replaced) {
			$this->commands[] = $replacement;
		}
		$this->adjustPendingCreates($replacement, 1);
		if ($this->planningPrimary?->source === $source) {
			$this->planningPrimary = $replacement;
		}

		$rec = $replacement->getRecord();
		if ($rec !== null) {
			$this->primaryCommands[spl_object_id($rec)] = $replacement;
		}
		$this->participate($replacement->getCollection());
		$this->replacedStrategies[$srcOid] = true;
		$this->progressVersion++;
	}

	public function getNow(): DateTimeImmutable
	{
		return $this->now;
	}

	public function isStalled(): bool
	{
		return $this->stalled;
	}

	/** Signal progress outside managed state when needed (e.g. external effect completed). */
	public function reportProgress(): void
	{
		$this->progressVersion++;
	}

	/** @internal Used by the dispatcher to detect progress at the current hook point. */
	public function progressVersion(): int
	{
		return $this->progressVersion;
	}

	/** @internal Used by the dispatcher when opening the final stalled round. */
	public function markStalled(bool $stalled): void
	{
		$this->stalled = $stalled;
	}

	/** Return the primary Command for $record in this attempt, if any. */
	public function primaryCommandFor(Record $record): ?Command
	{
		if ($this->planningPrimary?->getRecord() === $record) {
			return $this->planningPrimary;
		}

		return $this->primaryCommands[spl_object_id($record)] ?? null;
	}

	/** @internal A later replacement must write its own link after intervening mutations. */
	public function canMergeReplacementIntoCreate(Command $command): bool
	{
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

	/** Add an independent or derived command to the attempt (without replacing the primary command). */
	public function addCommand(Command $command): void
	{
		$this->admitCommand($command);
		$this->commands[] = $command;
		$this->adjustPendingCreates($command, 1);
		$this->participate($command->getCollection());
		$rec = $command->getRecord();
		if ($rec !== null) {
			$oid = spl_object_id($rec);
			if (! isset($this->primaryCommands[$oid]) || $this->primaryCommands[$oid]->isFrozen()) {
				$this->primaryCommands[$oid] = $command;
			}
		}
	}

	private function admitCommand(Command $command): void
	{
		$this->bindCollection?->__invoke($command->getCollection());
		$this->admitChange($command->source);
	}

	private function admitChange(ChangeSet $change): void
	{
		if ($this->bindCollection === null) {
			return;
		}

		($this->bindCollection)($change->getCollection());
		foreach ($change->getRelations() as $relation) {
			$targets = $relation instanceof RelationReplace ? $relation->targets : [$relation->target];
			foreach ($targets as $target) {
				($this->bindCollection)($target->collection);
			}
		}
	}

	/** @internal Includes frozen CREATEs while the round is still being prepared. */
	public function hasPendingCreate(Record $record): bool
	{
		return ($this->pendingCreates[spl_object_id($record)] ?? 0) > 0;
	}

	private function adjustPendingCreates(Command $command, int $delta): void
	{
		if ($command->kind === ChangeOperation::Create && ($record = $command->getRecord()) !== null) {
			$id = spl_object_id($record);
			$this->pendingCreates[$id] = ($this->pendingCreates[$id] ?? 0) + $delta;
		}
	}

	/** @return list<Command> */
	public function getCommands(): array
	{
		return $this->commands;
	}

	/**
	 * @internal Prepare commands already registered during planning.
	 * @param Closure(Command): void $prepare
	 * @return list<Command>
	 */
	public function preparePendingCommands(Closure $prepare): array
	{
		$batch = array_slice($this->commands, $this->nextCommand);
		foreach ($batch as $command) {
			$prepare($command);
			foreach ($command->getDependencies() as $dependency) {
				$this->bindCollection?->__invoke($dependency->getCollection());
			}
		}
		$this->nextCommand = count($this->commands);
		$this->pendingCreates = [];

		return $batch;
	}

	/**
	 * Orchestrate stateless local planning: build primary commands, dispatch
	 * PlanHook::Plan (when a HookRegistry is present), and dispatch relation changes
	 * (unlinks -> links -> replaces) to the planner configured on the relation.
	 *
	 * @param list<ChangeSet> $changeSets
	 * @return list<Command> Commands produced in this planning round.
	 */
	public function plan(
		array $changeSets,
		?HookRegistry $hooks = null,
		?ServiceResolverInterface $services = null,
		?NestedCreations $nestedCreations = null,
	): array {
		$this->nestedCreations ??= $nestedCreations;
		$this->planningServices = $services ?? $this->planningServices;
		$services = $this->planningServices;
		$roundStart = count($this->commands);
		foreach ($changeSets as $change) {
			$this->admitChange($change);
			$change->freeze();
			$this->participate($change->getCollection());
			$cmd = null;
			if ($change->operation !== null) {
				$cmd = Command::fromChangeSet($change);
				$this->nestedCreations?->claim($cmd);
				$this->access?->authorizeIntent($cmd, $this);
				$this->addCommand($cmd);
			}
			if ($hooks !== null) {
				$handlers = $hooks->handlersFor(PlanHook::Plan, $change->getCollection()->getName());
				$record = $change->getRecord();
				$primary = $record === null ? null : $this->primaryCommandFor($record);
				if ($primary !== null && $cmd !== null && $primary->source->getSubmissionPhase() !== $change->getSubmissionPhase()) {
					$this->planningPrimary = $cmd;
				}

				try {
					Planning::dispatch($handlers, $change, $this);
				} finally {
					$this->planningPrimary = null;
				}
			}
		}

		$recordStore = $this->recordStore ?? new RecordStore();

		$replacements = [];
		foreach (['unlink', 'link', 'replace'] as $phase) {
			foreach ($changeSets as $change) {
				$owner = $change->getRecord();
				if ($owner === null) {
					continue;
				}
				foreach ($change->getRelations() as $delta) {
					$matches = match ($phase) {
						'unlink' => $delta instanceof RelationLink && $delta->action === 'unlink',
						'link' => $delta instanceof RelationLink && $delta->action === 'link',
						'replace' => $delta instanceof RelationReplace,
					};
					if (! $matches) {
						continue;
					}

					if (! $owner->collection->hasRelation($delta->relation)) {
						throw new RuntimeException("Unknown relation '{$owner->collection->getName()}.{$delta->relation}'.");
					}
					$rel = $owner->collection->getRelation($delta->relation);

					$mutation = match (true) {
						$delta instanceof RelationReplace => RelationMutation::replace($owner, $delta->targets, $delta),
						$delta->action === 'link' => RelationMutation::link($owner, $delta->target, source: $delta),
						default => RelationMutation::unlink($owner, $delta->target, $delta),
					};

					if ($delta instanceof RelationReplace && $delta->submissionPhase !== null) {
						$replacements[] = [$rel, $mutation, $delta->submissionPhase];
					} else {
						$this->plannedRelations[] = [$rel, $mutation];
						RelationDispatcher::plan($rel, $mutation, $recordStore, $this, $services);
					}
				}
			}
		}

		usort($replacements, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
		foreach ($replacements as [$relation, $mutation]) {
			$this->plannedRelations[] = [$relation, $mutation];
			RelationDispatcher::plan($relation, $mutation, $recordStore, $this, $services);
		}

		$roundEnd = count($this->commands);
		$replacementCount = count($this->replacedStrategies);
		$round = array_slice($this->commands, $roundStart);
		KnownInverses::observe($changeSets, $round, $recordStore, $this, $hooks);

		// Inverse hooks may append or replace commands.
		if (count($this->commands) !== $roundEnd || count($this->replacedStrategies) !== $replacementCount) {
			return array_slice($this->commands, $roundStart);
		}

		return $round;
	}

	/** @internal Planeja os ChangeSets agendados em ExecutionHook::After. */
	public function planScheduled(
		?HookRegistry $hooks = null,
		?ServiceResolverInterface $services = null,
	): void {
		$scheduled = $this->drainScheduled();
		if ($scheduled !== []) {
			$this->plan($scheduled, $hooks, $services);
		}
	}

	/**
	 * Schedule a new immutable ChangeSet during ExecutionHook::After (same transaction, no recursive flush).
	 * Immediately freezes the ChangeSet and all of its internal collections.
	 */
	public function schedule(ChangeSet $changeSet): void
	{
		$this->admitChange($changeSet);
		$changeSet->freeze();
		$this->participate($changeSet->getCollection());
		$this->scheduled[] = $changeSet;
		$this->progressVersion++;
	}

	/**
	 * @internal Drain ChangeSets scheduled in ExecutionHook::After for execution in the same transaction.
	 * @return list<ChangeSet>
	 */
	public function drainScheduled(): array
	{
		$batch = $this->scheduled;
		$this->scheduled = [];

		return $batch;
	}

	/**
	 * @internal
	 * @param ?Closure(Record, string, bool &$found): mixed $reader
	 */
	public function setObservedFieldReader(?Closure $reader): void
	{
		$this->readObservedField = $reader;
	}

	/** @internal Record a provisional Outcome in exact execution order. */
	public function recordOutcome(Outcome $outcome): void
	{
		$this->outcomes[] = $outcome;
		$this->progressVersion++;
	}

	/** @return list<Outcome> */
	public function getOutcomes(): array
	{
		return $this->outcomes;
	}

	/**
	 * Provisional Key for the Record in this attempt:
	 * returns the confirmed Key on the Record or the key generated by an applied Outcome in this attempt.
	 */
	public function provisionalKey(Record $record): ?Key
	{
		if ($record->hasKey()) {
			return $record->getKey();
		}

		$pkCols = $record->collection->hasPrimaryKey() ? $record->collection->getPrimaryKey() : [];
		for ($i = count($this->outcomes) - 1; $i >= 0; $i--) {
			$outcome = $this->outcomes[$i];
			if (! $outcome->applied() || $outcome->command->getRecord() !== $record) {
				continue;
			}
			if ($outcome->generatedKey !== null) {
				return $outcome->generatedKey;
			}
			if ($pkCols !== [] && ($row = $outcome->getFirstRow()) !== null) {
				$tuple = KeyTuple::extract($pkCols, $row);
				if ($tuple !== null) {
					return $record->collection->getKey($tuple);
				}
			}
		}

		return null;
	}

	/**
	 * Provisional value observed during execution, falling back to ordered Outcomes.
	 * Limitation: returns null if the field was neither observed nor present in an applied Outcome/Command;
	 * callers requiring certainty about missing data must query the transaction connection or fail.
	 */
	public function provisionalField(Record $record, string $field, bool &$found = false): mixed
	{
		$found = false;
		$value = ($this->readObservedField)?->__invoke($record, $field, $found);
		if ($found) {
			return $value;
		}

		for ($i = count($this->outcomes) - 1; $i >= 0; $i--) {
			$outcome = $this->outcomes[$i];
			if (! $outcome->applied() || $outcome->command->getRecord() !== $record) {
				continue;
			}

			$row = $outcome->getFirstRow();
			if ($row !== null && array_key_exists($field, $row)) {
				$found = true;

				return $row[$field];
			}

			$values = $outcome->command->values;
			if ($values->has($field)) {
				$val = $values->get($field);
				if ($val instanceof ValueRef) {
					// Last write was a ValueRef not returned in $row: never resurrect an obsolete value.
					return null;
				}

				$found = true;

				return $val;
			}
		}

		return null;
	}

	/** Report whether a physical delete command has already applied to this Record in the attempt. */
	public function isProvisionallyDeleted(Record $record): bool
	{
		for ($i = count($this->outcomes) - 1; $i >= 0; $i--) {
			$outcome = $this->outcomes[$i];
			if ($outcome->applied() && $outcome->command->getRecord() === $record && $outcome->command->kind === ChangeOperation::Delete) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $columns
	 * @param array<string, mixed> $values
	 * @return list<int|string>|null
	 */
	private function extractConcreteTuple(array $columns, array $values): ?array
	{
		$tuple = [];
		foreach ($columns as $c) {
			if (! array_key_exists($c, $values)) {
				return null;
			}
			$v = $values[$c];
			if ($v instanceof ValueRef) {
				$field = $v->getFieldName();
				$found = false;
				$provisional = $this->provisionalField($v->record, $field, $found);
				$v = $found ? $provisional : ($v->record->has($field) ? $v->record->get($field) : null);
			}
			if (! is_int($v) && ! is_string($v)) {
				return null;
			}
			$tuple[] = $v;
		}

		return $tuple;
	}

	/**
	 * @param list<list<string>> $uniqueKeys
	 * @param array<string, mixed> $a
	 * @param array<string, mixed> $b
	 */
	private function matchesAnyUniqueKey(array $uniqueKeys, array $a, array $b): bool
	{
		foreach ($uniqueKeys as $uk) {
			foreach ($uk as $c) {
				if (! isset($a[$c], $b[$c]) || ! $this->valuesMatch($a[$c], $b[$c], unique: true)) {
					continue 2;
				}
			}

			return true;
		}

		return false;
	}

	private function valuesMatch(mixed $a, mixed $b, bool $unique = false): bool
	{
		$a = $this->resolveKnownPendingValue($a);
		$b = $this->resolveKnownPendingValue($b);

		if ($a instanceof ValueRef && $b instanceof ValueRef) {
			return $a->equals($b);
		}

		return $unique ? (is_int($a) || is_string($a)) && $a === $b : ValueComparison::equals($a, $b);
	}

	/** @param array<string, true> $visiting */
	private function resolveKnownPendingValue(mixed $value, array $visiting = []): mixed
	{
		if (! $value instanceof ValueRef) {
			return $value;
		}
		$field = $value->getFieldName();
		if ($value->record->has($field)) {
			return $value->record->get($field);
		}
		$key = spl_object_id($value->record) . ':' . $field;
		if (isset($visiting[$key])) {
			return $value;
		}
		$visiting[$key] = true;
		foreach ($this->commands as $cmd) {
			if ($cmd->kind !== ChangeOperation::Create || $cmd->getRecord() !== $value->record) {
				continue;
			}
			if ($cmd->values->has($field)) {
				$candidate = $cmd->values->get($field);
				// NULL is a placeholder for a generated key. Keep the record identity
				// until the database supplies the key, even when both IDs are null.
				if ($candidate === null) {
					return $value;
				}

				return $candidate instanceof ValueRef ? $this->resolveKnownPendingValue($candidate, $visiting) : $candidate;
			}
		}

		return $value;
	}
}
