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
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Persistence\SessionAccess;
use ON\Data\ORM\Relation\RelationMetadataResolver;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\ValueRef;
use ON\Data\Support\ServiceResolverInterface;
use ON\Database\Query\SelectBuilder;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use Throwable;
use function usort;
use WeakMap;

/**
 * Disposable state for a single flush() attempt. Everything here is discarded on rollback
 * without tainting durable Session state.
 *
 * Minimal responsibilities (relation-agnostic — no M2M, FK, or join knowledge):
 * - Fixed instant per attempt: getNow().
 * - Cooperative hook control at the current point: isStalled() and reportProgress().
 * - Local planning: primaryCommandFor() inspects the primary command and addCommand() registers new ones.
 * - Scheduling additional work in ExecutionHook::After: schedule(ChangeSet) (freezes on schedule).
 * - Provisional state and relation observations derived while executing the attempt.
 */
final class Attempt
{
	private ?RecordStore $transaction = null;
	/** @var array<array-key, array<string, true>> */
	private array $changedFields = [];

	/** @var list<ChangeSet> */
	private array $scheduled = [];

	public readonly Plan $plan;

	private ?Command $planningPrimary = null;

	private ?RecordStore $references = null;

	private ?ServiceResolverInterface $planningServices = null;

	/** @var array<int, Outcome> In execution order, keyed by command object identity. */
	private array $outcomes = [];

	/** @var array<int, RelationUnlink> Individual removals indexed for reuse and reconciliation. */
	private array $unlinkCommands = [];

	/** @var array<array-key, array<string, array<array-key, Command>>> */
	private array $unlinksByEndpoint = [];

	public function addUnlinkCommand(Command $command, RelationUnlink $unlink): void
	{
		$this->addCommand($command);
		$this->indexUnlink($command, $unlink);
	}

	private function indexUnlink(Command $command, RelationUnlink $unlink): void
	{
		$this->unlinkCommands[spl_object_id($command)] = $unlink;
		$this->unlinksByEndpoint[$unlink->owner->getIdentity()][$unlink->relation][$unlink->target->getIdentity()] = $command;
	}

	public function getUnlink(Command $command): ?RelationUnlink
	{
		return $this->unlinkCommands[spl_object_id($command)] ?? null;
	}

	public function unlinkCommandFor(Record $owner, string $name, Record $target): ?Command
	{
		$command = $this->unlinksByEndpoint[$owner->getIdentity()][$name][$target->getIdentity()] ?? null;

		return $command !== null && ! $command->isFrozen() ? $command : null;
	}

	/** @return array<array-key, array<string, array<array-key, true>>> Used during post-commit reconciliation. */
	public function appliedUnlinks(): array
	{
		$removed = [];
		foreach ($this->outcomes as $outcome) {
			$link = $this->getUnlink($outcome->command);
			if ($link !== null && $outcome->applied()) {
				$owner = $this->getResult($link->owner);
				$target = $this->getResult($link->target);
				$removed[$owner->getIdentity()][$link->relation][$target->getIdentity()] = true;
			}
		}

		return $removed;
	}

	/** @var array<int, bool> ChangeSet object IDs whose strategy has already been replaced. */
	private array $replacedStrategies = [];

	/** @var array<string, bool> Collections participating in this attempt. */
	private array $participatingCollections = [];

	private bool $stalled = false;
	private ?Throwable $stallReason = null;
	private int $progressVersion = 0;

	/** @var WeakMap<object, array<string, mixed>>|null */
	private ?WeakMap $metadata = null;

	/** @internal Shared by hooks within this attempt, including scheduled rounds. */
	public function metadata(object $subject, string $key, mixed $value): void
	{
		$this->metadata ??= new WeakMap();
		$data = $this->metadata[$subject] ?? [];
		if (array_key_exists($key, $data) && $data[$key] === $value) {
			return;
		}
		$data[$key] = $value;
		$this->metadata[$subject] = $data;
		$this->reportProgress();
	}

	/** @internal */
	public function getMetadata(object $subject, string $key, mixed $default = null): mixed
	{
		$data = $this->metadata[$subject] ?? [];

		return array_key_exists($key, $data) ? $data[$key] : $default;
	}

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
		private readonly ?Closure $query = null,
	) {
		$this->plan = new Plan();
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
		$this->bindCollection?->__invoke($key->getCollection());

		return ($this->references ??= new RecordStore())->identify($key);
	}

	/**
	 * Reuse a matching write or row by a complete declared unique key.
	 * A match with no changes needs no command.
	 *
	 * @param array<string, mixed> $values
	 * @param list<array{0: string, 1: mixed}> $agreements
	 */
	public function upsert(
		CollectionInterface $collection,
		array $values,
		array $agreements = [],
	): ?Command {
		$this->bindCollection?->__invoke($collection);
		$uniqueKeys = $collection->getUniqueKeys();
		foreach ($uniqueKeys as $uk) {
			$tuple = $this->extractConcreteTuple($uk, $values);
			if ($tuple === null) {
				continue;
			}
			$existing = $this->getStore()?->query(new RecordSlice($collection, $uk, $tuple))->getOne();
			if ($existing === null && ($this->transaction === null || ! $collection->hasPrimaryKey())) {
				$existing = $this->findInsertedRow($collection, $uk, $tuple);
			}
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

				return $cmd;
			}

			return null;
		}

		$pending = $this->findMatchingPendingCreate($collection, $uniqueKeys, $values);
		if ($pending !== null) {
			$this->coalescePendingCreate($collection, $pending, $values, $agreements);

			return $pending;
		}

		$record = new Record($collection);
		$cs = ChangeSet::create($record)->set($values);
		$cmd = Command::fromChangeSet($cs);
		foreach ($agreements as [$f, $v]) {
			$cmd->requireSame($f, $v);
		}
		$this->addCommand($cmd);

		return $cmd;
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

		foreach ($this->plan->getCommands() as $pending) {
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

	/** @param list<string> $columns @param list<scalar> $tuple */
	private function findInsertedRow(CollectionInterface $collection, array $columns, array $tuple): ?Record
	{
		foreach (array_reverse($this->outcomes) as $outcome) {
			$command = $outcome->command;
			$record = $outcome->insertResult;
			if ($record === null
				|| $command->getCollection() !== $collection || $this->isDeleted($record)) {
				continue;
			}
			$values = [];
			foreach ($columns as $column) {
				$values[$column] = $record->ref($column);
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

		$previous = $this->plan->add($replacement, $source);
		if ($previous !== null) {
			$this->nestedCreations?->transfer($previous, $replacement);
			if ($previous !== $replacement && ($unlink = $this->getUnlink($previous)) !== null) {
				unset($this->unlinkCommands[spl_object_id($previous)]);
				$this->indexUnlink($replacement, $unlink);
			}
			if (isset($this->metadata[$previous])) {
				$this->metadata[$replacement] = ($this->metadata[$replacement] ?? []) + $this->metadata[$previous];
			}
		}
		if ($this->planningPrimary?->source === $source) {
			$this->planningPrimary = $replacement;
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
		$this->stallReason = null;
	}

	/** @internal Retain the first unresolved dependency only for this round. */
	public function onStall(Throwable $reason): void
	{
		$this->stallReason ??= $reason;
	}

	/** @internal */
	public function getStallReason(): ?Throwable
	{
		return $this->stallReason;
	}

	/** Return the primary Command for $record in this attempt, if any. */
	public function primaryCommandFor(Record $record): ?Command
	{
		if ($record->getIdentity() === $this->planningPrimary?->getRecord()?->getIdentity()) {
			return $this->planningPrimary;
		}

		return $this->plan->getPrimary($record);
	}

	/** Add an independent or derived command to the attempt (without replacing the primary command). */
	public function addCommand(Command $command): void
	{
		$this->admitCommand($command);
		$this->plan->add($command);
		$this->participate($command->getCollection());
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
			if ($relation instanceof RelationUnlink && $relation->occurrence !== null) {
				($this->bindCollection)($relation->occurrence->collection);
			}
			foreach ($relation->getTargets() as $target) {
				($this->bindCollection)($target->collection);
			}
		}
	}

	/** @internal Includes frozen CREATEs while the round is still being prepared. */
	public function hasPendingCreate(Record $record): bool
	{
		$producer = $this->plan->getProducer($record);

		return $producer !== null && ! isset($this->outcomes[spl_object_id($producer)]);
	}

	/** @return list<Command> */
	public function getCommands(): array
	{
		return $this->plan->getCommands();
	}

	/** @internal @return list<Command> */
	public function getPending(): array
	{
		return $this->plan->getPending();
	}

	/** @internal @return list<string> */
	public function getReferencedFields(Command $producer): array
	{
		return $this->plan->getReferencedFields($producer);
	}

	/** @internal @return list<Command> */
	public function order(): array
	{
		foreach ($this->plan->getPending() as $command) {
			foreach ($command->getDependencies() as $dependency) {
				$this->bindCollection?->__invoke($dependency->getCollection());
			}
		}

		return $this->plan->order($this->outcomes);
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
		$roundStart = count($this->plan->getCommands());
		$this->planChanges($changeSets, $hooks);

		$recordStore = $this->getStore() ?? new RecordStore();

		$replacements = [];
		foreach ([RelationUnlink::class, RelationLink::class, RelationReplace::class] as $type) {
			foreach ($changeSets as $change) {
				foreach ($change->getRelations() as $mutation) {
					if (! $mutation instanceof $type) {
						continue;
					}
					$collection = $mutation->getOwner()->collection;
					$name = $mutation->getRelation();
					$rel = $collection->getRelation($name)
						?? throw new RuntimeException("Unknown relation '{$collection->getName()}.{$name}'.");

					if ($mutation instanceof RelationReplace && $mutation->submissionPhase !== null) {
						$replacements[] = [$rel, $mutation, $mutation->submissionPhase];
					} else {
						$this->plannedRelations[] = [$rel, $mutation];
						$this->planRelation($rel, $mutation, $recordStore, $services);
					}
				}
			}
		}

		usort($replacements, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
		foreach ($replacements as [$relation, $mutation]) {
			$this->plannedRelations[] = [$relation, $mutation];
			$this->planRelation($relation, $mutation, $recordStore, $services);
		}

		$round = array_slice($this->plan->getCommands(), $roundStart);
		if ($this->plannedRelations === []) {
			return $round;
		}

		$observations = RelationObservation::collect($changeSets, $round, $this, $hooks ?? new HookRegistry());
		if ($observations === []) {
			return $round;
		}

		// Observations notify planning hooks but never re-enter relation planning.
		$this->planChanges($observations, $hooks);

		return array_slice($this->plan->getCommands(), $roundStart);
	}

	/** @param list<ChangeSet> $changeSets */
	private function planChanges(array $changeSets, ?HookRegistry $hooks): void
	{
		foreach ($changeSets as $change) {
			$this->admitChange($change);
			$change->freeze();
		}
		foreach ($changeSets as $change) {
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
	}

	private function planRelation(
		RelationInterface $relation,
		RelationMutationInterface $mutation,
		RecordStore $recordStore,
		?ServiceResolverInterface $services,
	): void {
		$planner = RelationMetadataResolver::plannerFor($relation, $services)
			?? throw new RuntimeException(sprintf(
				"Relation '%s.%s' (%s) is read-only or has no configured planner.",
				$relation->getRelationPath()->getSource()->getName(),
				$relation->getName(),
				$relation::class,
			));

		Planning::relation($planner, $relation, $mutation, $recordStore, $this);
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

	public function query(CollectionInterface $collection, ?Closure $check = null): SelectQuery
	{
		if ($this->transaction === null || $this->query === null) {
			throw new LogicException('Transaction queries require an active Session flush.');
		}

		return ($this->query)($collection, $check ?? fn () => $this->transaction ?? throw new LogicException('Transaction has ended.'));
	}

	public function useTransaction(?RecordStore $store): void
	{
		$this->transaction = $store;
	}

	public function getStore(): ?RecordStore
	{
		return $this->transaction ?? $this->recordStore;
	}

	/** @return array<array-key, array<string, true>> */
	public function getChangedFields(): array
	{
		return $this->changedFields;
	}

	/** @param array<string, mixed> $values */
	public function ingest(Record $record, array $values): void
	{
		$store = $this->transaction ?? throw new LogicException('Write results require an active transaction.');
		$record = $this->getResult($record);
		$current = $store->ingest($record->collection, $values, $record);
		$id = $current->getIdentity();
		foreach ($values as $field => $_) {
			$this->changedFields[$id][$field] = true;
		}
	}

	public function readReference(ValueRef $reference): int|float|string|bool|null
	{
		$value = $this->resolve($reference);
		if ($value instanceof ValueRef) {
			throw new RuntimeException("Unresolved ValueRef '{$reference->record->collection->getName()}.{$reference->getFieldName()}'.");
		}

		return $value;
	}

	/** @internal Record a provisional Outcome in exact execution order. */
	public function recordOutcome(Outcome $outcome): void
	{
		$this->outcomes[spl_object_id($outcome->command)] = $outcome;
		$this->progressVersion++;
	}

	/** @return list<Outcome> */
	public function getOutcomes(): array
	{
		return array_values($this->outcomes);
	}

	/** An INSERT result owns its database identity. Pending targets never acquire one. */
	public function getResult(Record $target): Record
	{
		$producer = $this->plan->getProducer($target);

		return $producer === null ? $target : ($this->outcomes[spl_object_id($producer)]->insertResult ?? $target);
	}

	/** The active execution sees full readback, even when an Outcome projects fewer fields. */
	public function resolve(ValueRef $reference): int|float|string|bool|null|ValueRef
	{
		$field = $reference->getFieldName();
		$record = $this->getResult($reference->record);
		if ($this->transaction !== null) {
			if ($this->transaction->isDeleted($record)) {
				return $reference;
			}
			$current = $this->transaction->getCurrent($record);

			return $current->has($field) ? $current->get($field) : $reference;
		}
		foreach (array_reverse($this->outcomes) as $outcome) {
			$command = $outcome->command;
			$target = $command->getRecord();
			if (! $outcome->applied() || $target === null || $record->getIdentity() !== $this->getResult($target)->getIdentity()) {
				continue;
			}
			if ($command->logicalOperation === ChangeOperation::Delete) {
				return $reference;
			}
			$row = $outcome->insertResult?->getFields() ?? $outcome->getFirstRow() ?? [];
			if (array_key_exists($field, $row)) {
				return $row[$field];
			}
			if ($outcome->wasRecovered()) {
				// No input was written. Only the recovered row can supply this value.
				return $reference;
			}
			if ($command->values->has($field)) {
				// A later unresolved assignment supersedes any previous value.
				return $reference->resolve($command->values->getAll());
			}
		}

		return $reference->resolve(store: $this->recordStore);
	}

	/** Report whether a physical delete command has already applied to this Record in the attempt. */
	private function isDeleted(Record $record): bool
	{
		foreach (array_reverse($this->outcomes) as $outcome) {
			$target = $outcome->command->getRecord();
			if ($outcome->applied() && $target !== null && $record->getIdentity() === $this->getResult($target)->getIdentity() && $outcome->command->kind === ChangeOperation::Delete) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<string> $columns
	 * @param array<string, mixed> $values
	 * @return list<scalar>|null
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
				$v = $this->resolve($v);
			}
			if (! is_scalar($v)) {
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

		return $a === $b && (! $unique || is_scalar($a));
	}

	/** @param array<string, true> $visiting */
	private function resolveKnownPendingValue(mixed $value, array $visiting = []): mixed
	{
		if (! $value instanceof ValueRef) {
			return $value;
		}
		$field = $value->getFieldName();
		$resolved = $this->resolve($value);
		if (! $resolved instanceof ValueRef || $this->getResult($value->record) !== $value->record) {
			return $resolved;
		}
		$key = $value->record->getIdentity() . ':' . $field;
		if (isset($visiting[$key])) {
			return $value;
		}
		$visiting[$key] = true;
		$producer = $this->plan->getProducer($value->record);
		if ($producer === null || ! $producer->values->has($field)) {
			return $value;
		}
		$candidate = $producer->values->get($field);

		return $candidate instanceof ValueRef ? $this->resolveKnownPendingValue($candidate, $visiting) : ($candidate ?? $value);
	}
}
