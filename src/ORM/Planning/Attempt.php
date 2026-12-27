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
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use function ON\Data\Record\extractKeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use ON\Database\Query\SelectBuilder;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use function usort;

/**
 * Memória descartável de uma tentativa de flush(). Tudo aqui é descartado em rollback
 * sem contaminar o estado durável da Session.
 *
 * Responsabilidades mínimas (100% agnóstica a tipos de relação — sem M2M, FK ou junção):
 * - Instante fixo por tentativa: now().
 * - Cooperação de hooks no ponto atual: isStalled() e reportProgress().
 * - Planejamento local: primaryCommandFor() consulta o comando primário e addCommand() registra novos comandos.
 * - Agendamento de trabalho adicional em ExecutionHook::After: schedule(ChangeSet) (congela ao agendar).
 * - Estado provisório e reflexos inversos derivados da execução da tentativa.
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

	/** @var array<int, int> CREATEs por identidade de Record na rodada aberta. */
	private array $pendingCreates = [];

	/** @var list<Command> */
	private array $commands = [];

	private int $nextCommand = 0;

	private ?ServiceResolverInterface $planningServices = null;

	/** @var list<Outcome> */
	private array $outcomes = [];

	/** @var array<int, array{Record, string, Record}> Vínculos removidos por comando. */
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

	/** @return array<int, array<string, array<int, true>>> Usado na reconciliação após commit. */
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

	/** @var array<int, bool> ChangeSet object IDs que já tiveram estratégia substituída */
	private array $replacedStrategies = [];

	/** @var array<string, bool> coleções participantes desta tentativa */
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
		private readonly ?RecordStore $records = null,
		private readonly ?SessionAccess $access = null,
		private readonly ?Closure $bindCollection = null,
	) {
	}

	public function records(): ?RecordStore
	{
		return $this->records;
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

	/** @internal Obtém uma referência por chave sem publicá-la na sessão. */
	public function reference(Key $key): Record
	{
		return ($this->references ??= new RecordStore())->identify($key);
	}

	/**
	 * Registra marcação de cobertura para ser publicada na RecordStore somente após COMMIT.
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
	 * Agenda INSERT de um Record (ou reaproveita Record gerenciado/pendente quando uma uniqueKey declarada casa,
	 * inclusive via ValueRef::equals()). Nunca funde quando nenhuma uniqueKey declarada casa.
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
		$comparableValues = $collection->fieldAliases()->expandValues($values);
		$uniqueKeys = $collection->getUniqueKeys();
		foreach ($uniqueKeys as $uk) {
			$tuple = $this->extractConcreteTuple($uk, $comparableValues);
			if ($tuple === null) {
				continue;
			}
			$existing = $this->findProvisionalInsert($collection, $uk, $tuple)
				?? $this->records()?->findUnique($collection, $uk, $tuple);
			if ($existing === null) {
				continue;
			}
			$extra = array_diff_key($values, array_flip($collection->fieldAliases()->expandNames($uk)));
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

		$pending = $this->findMatchingPendingCreate($collection, $uniqueKeys, $comparableValues);
		if ($pending !== null) {
			$this->coalescePendingCreate($collection, $pending, $values, $agreements);

			/** @var Record $pendingRecord */
			$pendingRecord = $pending->record();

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
	 * @param array<string, mixed> $comparableValues
	 */
	private function findMatchingPendingCreate(
		CollectionInterface $collection,
		array $uniqueKeys,
		array $comparableValues,
	): ?Command {
		if ($uniqueKeys === []) {
			return null;
		}

		$aliases = $collection->fieldAliases();
		foreach ($this->commands as $pending) {
			if ($pending->isFrozen() || $pending->kind !== ChangeOperation::Create || $pending->record() === null || $pending->collection() !== $collection) {
				continue;
			}
			$pendingValues = $aliases->expandValues($pending->values->all());
			if ($this->matchesAnyUniqueKey($uniqueKeys, $pendingValues, $comparableValues)) {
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

		// Preserve the original spelling and concrete values, even for self-references.
		foreach ($values as $field => $val) {
			$assigned = $pending->values->assignedName($field);
			if ($pending->values->has($assigned)) {
				if ($pending->values->originOf($assigned) === Origin::User) {
					continue;
				}
				$val = $pending->values->get($assigned);
			}
			$pending->values->set($assigned, $val, Origin::User);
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
			$record = $command->record();
			if (! $outcome->applied() || $command->kind !== ChangeOperation::Create || $record === null
				|| $command->collection() !== $collection || $this->isProvisionallyDeleted($record)) {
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
	 * Substitui o Command primário gerado para $source (ex.: SoftDeletes traduzindo Delete -> Update).
	 * Estratégias concorrentes incompatíveis sobre o mesmo ChangeSet falham explicitamente.
	 */
	public function replacePrimaryCommand(ChangeSet $source, Command $replacement): void
	{
		$this->admitChange($source);
		$this->admitCommand($replacement);
		$srcOid = spl_object_id($source);
		if (isset($this->replacedStrategies[$srcOid])) {
			throw new LogicException(
				"Conflicting planning strategies for ChangeSet on '{$source->collection()->getName()}'.",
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
				$source->collection()->getName(),
				$source->operation->value,
				$replacement->logicalOperation->value,
			));
		}
		if ($replacement->target === $source->target && $replacement->collection() === $source->collection()) {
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

		$rec = $replacement->record();
		if ($rec !== null) {
			$this->primaryCommands[spl_object_id($rec)] = $replacement;
		}
		$this->participate($replacement->collection());
		$this->replacedStrategies[$srcOid] = true;
		$this->progressVersion++;
	}

	public function now(): DateTimeImmutable
	{
		return $this->now;
	}

	public function isStalled(): bool
	{
		return $this->stalled;
	}

	/** Sinaliza progresso fora do estado gerenciado quando necessário (ex.: efeito externo concluído). */
	public function reportProgress(): void
	{
		$this->progressVersion++;
	}

	/** @internal Usado pelo orquestrador para detectar progresso no ponto atual. */
	public function progressVersion(): int
	{
		return $this->progressVersion;
	}

	/** @internal Usado pelo orquestrador ao abrir rodada final de impasse. */
	public function markStalled(bool $stalled): void
	{
		$this->stalled = $stalled;
	}

	/** Devolve o Command primário de $record nesta tentativa se existir. */
	public function primaryCommandFor(Record $record): ?Command
	{
		if ($this->planningPrimary?->record() === $record) {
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
		foreach ($command->realizedItems() as $item) {
			if ($item instanceof RelationReplace && $item->submissionPhase !== null) {
				return false;
			}
		}

		return true;
	}

	/** Adiciona um comando independente ou derivado à tentativa (sem substituir o primário). */
	public function addCommand(Command $command): void
	{
		$this->admitCommand($command);
		$this->commands[] = $command;
		$this->adjustPendingCreates($command, 1);
		$this->participate($command->collection());
		$rec = $command->record();
		if ($rec !== null) {
			$oid = spl_object_id($rec);
			if (! isset($this->primaryCommands[$oid]) || $this->primaryCommands[$oid]->isFrozen()) {
				$this->primaryCommands[$oid] = $command;
			}
		}
	}

	private function admitCommand(Command $command): void
	{
		$this->bindCollection?->__invoke($command->collection());
		$this->admitChange($command->source);
	}

	private function admitChange(ChangeSet $change): void
	{
		if ($this->bindCollection === null) {
			return;
		}

		($this->bindCollection)($change->collection());
		foreach ($change->relations() as $relation) {
			$targets = $relation instanceof RelationReplace ? $relation->targets : [$relation->target];
			foreach ($targets as $target) {
				($this->bindCollection)($target->collection);
			}
		}
	}

	/** @internal Inclui CREATEs congelados enquanto a rodada ainda está em preparação. */
	public function hasPendingCreate(Record $record): bool
	{
		return ($this->pendingCreates[spl_object_id($record)] ?? 0) > 0;
	}

	private function adjustPendingCreates(Command $command, int $delta): void
	{
		if ($command->kind === ChangeOperation::Create && ($record = $command->record()) !== null) {
			$id = spl_object_id($record);
			$this->pendingCreates[$id] = ($this->pendingCreates[$id] ?? 0) + $delta;
		}
	}

	/** @return list<Command> */
	public function commands(): array
	{
		return $this->commands;
	}

	/**
	 * @internal Enrich prepara os comandos já registrados pelo planejamento.
	 * @param Closure(Command): void $prepare
	 * @return list<Command>
	 */
	public function preparePendingCommands(Closure $prepare): array
	{
		$batch = array_slice($this->commands, $this->nextCommand);
		foreach ($batch as $command) {
			$prepare($command);
			foreach ($command->dependencies() as $dependency) {
				$this->bindCollection?->__invoke($dependency->collection());
			}
		}
		$this->nextCommand = count($this->commands);
		$this->pendingCreates = [];

		return $batch;
	}

	/**
	 * Orquestra planejamento local 100% stateless: cria comandos primários, despacha
	 * PlanHook::Plan (se houver HookRegistry) e despacha alterações relacionais
	 * (unlinks -> links -> replaces) para o Planner da RelationInterface real do master.
	 * Zero clone, zero inverses(), zero conhecimento de FK/M2M.
	 *
	 * @param list<ChangeSet> $changeSets
	 * @return list<Command> Comandos produzidos nesta rodada de planejamento.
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
			$this->participate($change->collection());
			$cmd = null;
			if ($change->operation !== null) {
				$cmd = Command::fromChangeSet($change);
				$this->nestedCreations?->claim($cmd);
				$this->access?->authorizeIntent($cmd, $this);
				$this->addCommand($cmd);
			}
			if ($hooks !== null) {
				$handlers = $hooks->handlersFor(PlanHook::Plan, $change->collection()->getName());
				$record = $change->record();
				$primary = $record === null ? null : $this->primaryCommandFor($record);
				if ($primary !== null && $cmd !== null && $primary->source->submissionPhase() !== $change->submissionPhase()) {
					$this->planningPrimary = $cmd;
				}

				try {
					Planning::dispatch($handlers, $change, $this);
				} finally {
					$this->planningPrimary = null;
				}
			}
		}

		$memory = $this->records() ?? new RecordStore();

		$replacements = [];
		foreach (['unlink', 'link', 'replace'] as $phase) {
			foreach ($changeSets as $change) {
				$owner = $change->record();
				if ($owner === null) {
					continue;
				}
				foreach ($change->relations() as $delta) {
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
						RelationDispatcher::plan($rel, $mutation, $memory, $this, $services);
					}
				}
			}
		}

		usort($replacements, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
		foreach ($replacements as [$relation, $mutation]) {
			$this->plannedRelations[] = [$relation, $mutation];
			RelationDispatcher::plan($relation, $mutation, $memory, $this, $services);
		}

		$roundEnd = count($this->commands);
		$replacementCount = count($this->replacedStrategies);
		$round = array_slice($this->commands, $roundStart);
		KnownInverses::observe($changeSets, $round, $memory, $this, $hooks);

		// Hooks da inversa podem acrescentar ou substituir comandos.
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
	 * Agenda um novo ChangeSet imutável durante ExecutionHook::After (mesma transação, sem flush recursivo).
	 * Congela imediatamente o ChangeSet e todas as suas coleções internas.
	 */
	public function schedule(ChangeSet $changeSet): void
	{
		$this->admitChange($changeSet);
		$changeSet->freeze();
		$this->participate($changeSet->collection());
		$this->scheduled[] = $changeSet;
		$this->progressVersion++;
	}

	/**
	 * @internal Drena os ChangeSets agendados em ExecutionHook::After para execução na mesma transação.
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

	/** @internal Registra um Outcome provisório na ordem exata de execução. */
	public function recordOutcome(Outcome $outcome): void
	{
		$this->outcomes[] = $outcome;
		$this->progressVersion++;
	}

	/** @return list<Outcome> */
	public function outcomes(): array
	{
		return $this->outcomes;
	}

	/**
	 * Chave provisória do Record na tentativa:
	 * retorna a Key já confirmada no Record ou a gerada em um Outcome aplicado desta tentativa.
	 */
	public function provisionalKey(Record $record): ?Key
	{
		if ($record->hasKey()) {
			return $record->key();
		}

		$pkCols = collectionPrimaryKey($record->collection);
		for ($i = count($this->outcomes) - 1; $i >= 0; $i--) {
			$outcome = $this->outcomes[$i];
			if (! $outcome->applied() || $outcome->command->record() !== $record) {
				continue;
			}
			if ($outcome->generatedKey !== null) {
				return $outcome->generatedKey;
			}
			if ($pkCols !== [] && ($row = $outcome->firstRow()) !== null) {
				$tuple = extractKeyTuple($pkCols, $row);
				if ($tuple !== null) {
					return $record->collection->getKey($tuple);
				}
			}
		}

		return null;
	}

	/**
	 * Valor provisório observado na execução, com fallback pelos Outcomes ordenados.
	 * Limite: retorna null se o campo não foi observado nem apareceu em um Outcome/Command aplicado;
	 * quem exige certeza sobre dado ausente deve consultar a conexão na transação ou falhar.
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
			if (! $outcome->applied() || $outcome->command->record() !== $record) {
				continue;
			}

			$row = $outcome->firstRow();
			if ($row !== null) {
				foreach ($record->collection->fieldAliases()->group($field) as $alias) {
					if (array_key_exists($alias, $row)) {
						$found = true;

						return $row[$alias];
					}
				}
			}

			$values = $outcome->command->values;
			if ($values->has($field)) {
				$val = $values->get($field);
				if ($val instanceof ValueRef) {
					// Última escrita foi ValueRef sem retorno em $row: nunca ressuscitar valor anterior obsoleto.
					return null;
				}

				$found = true;

				return $val;
			}
		}

		return null;
	}

	/** Indica se um comando de exclusão física já aplicou sobre este Record na tentativa. */
	public function isProvisionallyDeleted(Record $record): bool
	{
		for ($i = count($this->outcomes) - 1; $i >= 0; $i--) {
			$outcome = $this->outcomes[$i];
			if ($outcome->applied() && $outcome->command->record() === $record && $outcome->command->kind === ChangeOperation::Delete) {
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
				$field = $v->fieldName();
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

		return $a === $b && (! $unique || $a !== null);
	}

	/** @param array<string, true> $visiting */
	private function resolveKnownPendingValue(mixed $value, array $visiting = []): mixed
	{
		if (! $value instanceof ValueRef) {
			return $value;
		}
		$field = $value->fieldName();
		if ($value->record->has($field)) {
			return $value->record->get($field);
		}
		$key = spl_object_id($value->record) . ':' . $field;
		if (isset($visiting[$key])) {
			return $value;
		}
		$visiting[$key] = true;
		foreach ($this->commands as $cmd) {
			if ($cmd->kind !== ChangeOperation::Create || $cmd->record() !== $value->record) {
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
