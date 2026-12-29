<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_combine;
use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function array_replace;
use function array_slice;
use function array_values;
use Closure;
use function count;
use DateTimeImmutable;
use function in_array;
use function is_int;
use function is_string;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Key;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Persistence\SessionAccess;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Relation\RelationDispatcher;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use function ON\Data\Record\extractKeyTuple;
use function ON\Data\Record\fieldValuesEqual;
use function ON\Data\Record\followLink;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use function ON\Data\Record\specKey;
use ON\Data\Record\ValueRef;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Support\ServiceResolverInterface;
use ON\Database\Query\SelectBuilder;
use RuntimeException;
use function spl_object_id;
use function sprintf;
use WeakMap;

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
	/** @var array<int, array<int, array{record: Record, observed: array<string, mixed>, masked: array<string, true>, state: 'created'|'updated'|'removed'|'evicted'}>> */
	private array $changes = [];

	/** @var array<int, Record> Provisional record oid => canonical record recovered from an ignored insert. */
	private array $aliases = [];

	/**
	 * @var array<int,
	 *     array{type: 'ingest', record: Record, values: array<string, mixed>}
	 *     |array{type: 'remove', record: Record}
	 *     |array{type: 'evict', record: Record, fields: array<string, mixed>, confirmed: array<string, mixed>}
	 *     |array{type: 'invalidate_collection', col: CollectionInterface}
	 *     |array{type: 'invalidate_slice', col: CollectionInterface, sliceCols: list<string>, sliceVals: list<int|string>}
	 *     |array{type: 'invalidate_fields', col: CollectionInterface, fields: list<string>}
	 *     |array{type: 'mark_coverage', col: CollectionInterface, sliceCols: list<string>, sliceVals: list<int|string>, coverage: RelationCoverage, refs: list<Record>}
	 * >
	 */
	private array $effects = [];

	private int $nextEffectSeq = 0;

	/** @var array<int, true> Records whose planned writes assume a newly inserted row. */
	private array $mustInsert = [];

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
		$owner = $this->canonical($owner);
		$target = $this->canonical($target);
		$this->addCommand($command);
		$this->unlinkCommands[spl_object_id($command)] = [$owner, $name, $target];
		$this->unlinksByEndpoint[spl_object_id($owner)][$name][spl_object_id($target)] = $command;
	}

	public function unlinkCommandFor(Record $owner, string $name, Record $target): ?Command
	{
		$owner = $this->canonical($owner);
		$target = $this->canonical($target);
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
				$removed[spl_object_id($this->canonical($owner))][$name][spl_object_id($this->canonical($target))] = true;
			}
		}

		return $removed;
	}

	/** @var list<array{collection: CollectionInterface, columns: list<string>, values: list<mixed>, coverage: RelationCoverage, after: list<Command>, effectStart: int, owner: ?Record}> */
	private array $roundCoverageMarks = [];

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

	/** @internal */
	public function recordPlannedRelation(RelationInterface $relation, RelationMutation $mutation): void
	{
		$this->plannedRelations[] = [$relation, $mutation];
	}

	/** Confirmed pre-attempt store. Use Attempt lookup methods for effective flush state. */
	public function records(): ?RecordStore
	{
		return $this->records;
	}

	/** @return array<string, mixed> Effective fields for $record (empty if removed or evicted). */
	public function fields(Record $record): array
	{
		$target = $this->canonical($record);
		$entry = $this->changes[spl_object_id($target->collection)][spl_object_id($target)] ?? null;
		if ($entry === null) {
			return $target->fields();
		}
		if ($entry['state'] === 'removed' || $entry['state'] === 'evicted') {
			return [];
		}
		$fields = array_replace($target->fields(), $entry['observed']);

		return $entry['masked'] === [] ? $fields : array_diff_key($fields, $entry['masked']);
	}

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function findUnique(CollectionInterface $collection, array $fields, array $values): ?Record
	{
		$colId = spl_object_id($collection);
		$encoded = RecordStore::encodeTuple($values);
		foreach ($this->changes[$colId] ?? [] as $entry) {
			if ($entry['state'] === 'removed' || $entry['state'] === 'evicted') {
				continue;
			}
			$tuple = extractKeyTuple($fields, $this->fields($entry['record']));
			if ($tuple !== null && RecordStore::encodeTuple($tuple) === $encoded) {
				return $entry['record'];
			}
		}
		$candidate = $this->records?->findUnique($collection, $fields, $values);

		return $candidate !== null && ! isset($this->changes[$colId][spl_object_id($candidate)]) ? $candidate : null;
	}

	/** @param array<string, mixed> $fieldMap */
	public function findMatchingUnique(CollectionInterface $collection, array $fieldMap): ?Record
	{
		$found = null;
		foreach ($collection->getUniqueKeys() as $key) {
			$tuple = extractKeyTuple($key, $fieldMap);
			if ($tuple === null) {
				continue;
			}
			$candidate = $this->findUnique($collection, $key, $tuple);
			if ($candidate !== null) {
				if ($found !== null && $found !== $candidate) {
					throw new RuntimeException("Ambiguous unique key match on '{$collection->getName()}'.");
				}
				$found = $candidate;
			}
		}

		return $found;
	}

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 * @return list<Record>
	 */
	public function findBy(CollectionInterface $collection, array $fields, array $values): array
	{
		return $this->effectiveRecords($collection, [$fields, $values]);
	}

	/** @internal @param array{0: list<string>, 1: list<int|string>}|null $slice @return list<Record> */
	public function effectiveRecords(CollectionInterface $collection, ?array $slice = null): array
	{
		$changes = $this->changes[spl_object_id($collection)] ?? [];
		$encoded = $slice === null ? null : RecordStore::encodeTuple($slice[1]);
		$confirmed = $slice === null
			? ($this->records?->recordsOf($collection) ?? [])
			: ($this->records?->findBy($collection, $slice[0], $slice[1]) ?? []);
		$matches = function (Record $record) use ($slice, $encoded): bool {
			if ($slice === null) {
				return true;
			}
			$tuple = extractKeyTuple($slice[0], $this->fields($record));

			return $tuple !== null && RecordStore::encodeTuple($tuple) === $encoded;
		};

		$result = [];
		$seen = [];
		foreach ($confirmed as $record) {
			$oid = spl_object_id($record);
			$entry = $changes[$oid] ?? null;
			if ($entry !== null && ($entry['state'] === 'removed' || $entry['state'] === 'evicted' || ! $matches($record))) {
				continue;
			}
			$seen[$oid] = true;
			$result[] = $record;
		}
		foreach ($changes as $oid => $entry) {
			if (! isset($seen[$oid]) && $entry['state'] !== 'removed' && $entry['state'] !== 'evicted' && $matches($entry['record'])) {
				$result[] = $entry['record'];
			}
		}

		return $result;
	}

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	public function coverage(CollectionInterface $collection, array $fields, array $values): RelationCoverage
	{
		$confirmed = $this->sliceCoverageOverride($collection, $fields, $values)
			?? ($this->records?->coverage($collection, $fields, $values) ?? RelationCoverage::Unknown);

		return $confirmed === RelationCoverage::Full || $this->findBy($collection, $fields, $values) === []
			? $confirmed
			: RelationCoverage::Partial;
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function follow(Record $source, RelationSchema $link): array
	{
		$target = $this->canonical($source);
		$entry = $this->changes[spl_object_id($target->collection)][spl_object_id($target)] ?? null;
		if ($entry !== null && ($entry['state'] === 'removed' || $entry['state'] === 'evicted')) {
			return ['members' => [], 'coverage' => RelationCoverage::Unknown];
		}

		return followLink(
			$target,
			$link,
			$this->fields($target),
			$this->findUnique(...),
			function (CollectionInterface $col, array $fields, array $values) use ($entry): array {
				$members = $this->findBy($col, $fields, $values);
				$coverage = ($entry['state'] ?? null) === 'created' && $this->sliceCoverageOverride($col, $fields, $values) === null
					? RelationCoverage::Full
					: $this->coverage($col, $fields, $values);

				return ['members' => $members, 'coverage' => $coverage];
			},
		);
	}

	public function readReference(ValueRef $reference): mixed
	{
		$fields = $this->fields($reference->record);
		$field = $reference->fieldName();
		if (array_key_exists($field, $fields)) {
			return $fields[$field];
		}

		throw new RuntimeException("Unresolved ValueRef '{$reference->record->collection->getName()}.{$field}'.");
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
	 * @param list<Command> $afterCommands
	 */
	public function markCoverageOnCommit(
		CollectionInterface $collection,
		array $columns,
		array $values,
		RelationCoverage $coverage,
		array $afterCommands = [],
		?Record $owner = null,
	): void {
		$this->roundCoverageMarks[] = [
			'collection' => $collection,
			'columns' => $columns,
			'values' => $values,
			'coverage' => $coverage,
			'after' => $afterCommands,
			'effectStart' => $this->nextEffectSeq,
			'owner' => $owner,
		];
	}

	/**
	 * @internal Flush coverage marks whose command dependencies have executed.
	 * @param WeakMap<Command, true> $executed
	 */
	public function flushReadyCoverageMarks(WeakMap $executed): void
	{
		$this->flushCoverageMarks($executed);
	}

	/** @internal Flush open-round coverage marks into the ordered effects stream. */
	public function completeRound(): void
	{
		$this->flushCoverageMarks(null);
	}

	/** @param WeakMap<Command, true>|null $executed */
	private function flushCoverageMarks(?WeakMap $executed): void
	{
		if ($this->roundCoverageMarks === []) {
			return;
		}
		$remaining = [];
		$effectEnd = $this->nextEffectSeq;
		foreach ($this->roundCoverageMarks as $mark) {
			if ($executed !== null) {
				foreach ($mark['after'] as $dep) {
					if (! isset($executed[$dep])) {
						$remaining[] = $mark;

						continue 2;
					}
				}
			}
			$resolved = [];
			$refs = $mark['owner'] === null ? [] : [$this->canonical($mark['owner'])];
			foreach ($mark['values'] as $v) {
				if ($v instanceof ValueRef) {
					$refs[] = $this->canonical($v->record);
					$fields = $this->fields($v->record);
					$field = $v->fieldName();
					if (! array_key_exists($field, $fields)) {
						continue 2;
					}
					$v = $fields[$field];
				}
				if (! is_int($v) && ! is_string($v)) {
					throw new RuntimeException('Coverage slice value must resolve to int|string.');
				}
				$resolved[] = $v;
			}
			$encoded = RecordStore::encodeTuple($resolved);
			foreach ($this->effects as $seq => $effect) {
				if ($seq < $mark['effectStart']) {
					continue;
				}
				if ($seq >= $effectEnd) {
					break;
				}
				if ($effect['type'] === 'evict' && $effect['record']->collection === $mark['collection']) {
					foreach ([$effect['fields'], $effect['confirmed']] as $candidateFields) {
						$tuple = extractKeyTuple($mark['columns'], $candidateFields);
						if ($tuple !== null && RecordStore::encodeTuple($tuple) === $encoded) {
							continue 3;
						}
					}
				}
			}
			$this->effects[$this->nextEffectSeq++] = [
				'type' => 'mark_coverage',
				'col' => $mark['collection'],
				'sliceCols' => $mark['columns'],
				'sliceVals' => $resolved,
				'coverage' => $mark['coverage'],
				'refs' => $refs,
			];
		}
		$this->roundCoverageMarks = $remaining;
	}

	/** @internal @param list<string> $fields */
	public function invalidateFields(CollectionInterface $collection, array $fields): void
	{
		if ($fields !== []) {
			$this->effects[$this->nextEffectSeq++] = ['type' => 'invalidate_fields', 'col' => $collection, 'fields' => $fields];
		}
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
		$uniqueKeys = $collection->getUniqueKeys();
		foreach ($uniqueKeys as $uk) {
			$tuple = $this->extractConcreteTuple($uk, $values);
			if ($tuple === null) {
				continue;
			}
			$existing = $this->findUnique($collection, $uk, $tuple);
			if ($existing === null) {
				continue;
			}
			$extra = array_diff_key($values, array_flip($uk));
			if ($extra !== []) {
				$cmd = Command::fromChangeSet(ChangeSet::update($existing)->set($extra));
				$this->addAgreements($cmd, $agreements);
				$this->addCommand($cmd);

				return [$existing, $cmd];
			}

			return [$existing, null];
		}

		$pending = $this->findMatchingPendingCreate($collection, $uniqueKeys, $values);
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
		$this->addAgreements($cmd, $agreements);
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
			if ($pending->isFrozen() || $pending->kind !== ChangeOperation::Create || $pending->record() === null || $pending->collection() !== $collection) {
				continue;
			}
			if ($this->matchesAnyUniqueKey($uniqueKeys, $pending->values->all(), $values)) {
				return $pending;
			}
		}

		return null;
	}

	/** @param list<array{0: string, 1: mixed}> $agreements */
	private function addAgreements(Command $command, array $agreements): void
	{
		foreach ($agreements as [$field, $value]) {
			$command->requireSame($field, $value);
		}
	}

	private function coalescePendingCreate(
		CollectionInterface $collection,
		Command $pending,
		array $values,
		array $agreements,
	): void {
		foreach ($values as $field => $val) {
			if ($pending->values->has($field) && ! $this->valuesMatch($pending->values->get($field), $val, identity: false)) {
				throw new RuntimeException("Conflicting value for '{$collection->getName()}.{$field}' on coalesced pending insert.");
			}
		}

		// Preserve concrete values, even for self-references.
		foreach ($values as $field => $val) {
			if ($pending->values->has($field)) {
				if ($pending->values->originOf($field) === Origin::User) {
					continue;
				}
				$val = $pending->values->get($field);
			}
			$pending->values->set($field, $val, Origin::User);
		}
		$this->addAgreements($pending, $agreements);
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
			$this->primaryCommands[spl_object_id($this->canonical($rec))] = $replacement;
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
		$target = $this->canonical($record);
		if ($this->planningPrimary !== null && ($planningRecord = $this->planningPrimary->record()) !== null
			&& $this->canonical($planningRecord) === $target) {
			return $this->planningPrimary;
		}

		return $this->primaryCommands[spl_object_id($target)] ?? null;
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
			$oid = spl_object_id($this->canonical($rec));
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
		return ($this->pendingCreates[spl_object_id($this->canonical($record))] ?? 0) > 0;
	}

	/** @internal True when an open-round Create for $record is guaranteed to insert a new row. */
	public function expectsNewInsert(Record $record): bool
	{
		$target = $this->canonical($record);
		if (! $this->hasPendingCreate($target)) {
			return false;
		}
		foreach ($this->commands as $cmd) {
			$cmdRecord = $cmd->record();
			if (! $cmd->isFrozen() && $cmd->kind === ChangeOperation::Create && $cmdRecord !== null && $this->canonical($cmdRecord) === $target) {
				if ($cmd->ignoresIfExists()) {
					return false;
				}
				$this->mustInsert[spl_object_id($cmdRecord)] = true;

				return true;
			}
		}

		return false;
	}

	private function adjustPendingCreates(Command $command, int $delta): void
	{
		if ($command->kind === ChangeOperation::Create && ($record = $command->record()) !== null) {
			$id = spl_object_id($this->canonical($record));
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

		RelationDispatcher::planRound($changeSets, $roundStart, $this, $hooks, $services);

		return array_slice($this->commands, $roundStart);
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

	/** @internal @param array<string, mixed>|null $observed */
	public function recordOutcome(Outcome $outcome, ?array $observed = null): void
	{
		$command = $outcome->command;
		$record = $command->record();
		if ($record !== null) {
			if ($command->kind === ChangeOperation::Create && $outcome->affectedRows === 0
				&& isset($this->mustInsert[spl_object_id($record)])) {
				throw new RuntimeException("Create on '{$record->collection->getName()}' did not insert a new row as required by planned writes.");
			}
			if ($outcome->applied()) {
				if ($command->kind === ChangeOperation::Delete || $command->logicalOperation === ChangeOperation::Delete) {
					$this->stageRemoval($record, 'remove');
				} else {
					[$values, $masked] = $observed === null ? $this->deriveObserved($outcome) : [$observed, []];
					if ($command->kind === ChangeOperation::Create && $outcome->affectedRows === 0) {
						if ($command->ignoresIfExists()) {
							if ($values !== []) {
								$known = $this->findMatchingUnique($record->collection, $values);
								if ($known !== null) {
									if (($knownKey = $this->provisionalKey($known)) !== null) {
										foreach ($knownKey->getValues() as $pkField => $pkVal) {
											if (array_key_exists($pkField, $values) && $values[$pkField] !== $pkVal) {
												throw new RuntimeException(
													"Identity collision on '{$record->collection->getName()}': recovered row primary key '{$pkField}' disagrees with managed Record.",
												);
											}
										}
									}
									if ($known !== $record) {
										$this->aliases[spl_object_id($record)] = $known;
									}
								}
								$this->stageIngest($known ?? $record, $values, created: false, checkCollision: false, masked: $masked);
							}
						} else {
							$this->stageIngest($record, $values, created: ! ($this->records?->contains($record) ?? false), checkCollision: true, masked: $masked);
						}
					} else {
						$created = $command->kind === ChangeOperation::Create && ! ($this->records?->contains($record) ?? false);
						$this->stageIngest($record, $values, created: $created, checkCollision: $command->kind === ChangeOperation::Create, masked: $masked);
					}
				}
			}
		}

		$this->outcomes[] = $outcome;
		$this->progressVersion++;
	}

	/** @internal @param array<string, mixed> $values */
	public function stageUpdate(Record $record, array $values): void
	{
		$this->stageIngest($record, $values, created: false, checkCollision: false, masked: []);
	}

	/** @internal @param 'remove'|'evict' $type */
	public function stageRemoval(Record $record, string $type): void
	{
		$target = $this->canonical($record);
		$effect = $type === 'evict'
			? ['type' => 'evict', 'record' => $target, 'fields' => $this->fields($target), 'confirmed' => $target->fields()]
			: ['type' => 'remove', 'record' => $target];
		$this->changes[spl_object_id($target->collection)][spl_object_id($target)] = [
			'record' => $target,
			'observed' => [],
			'masked' => [],
			'state' => $type === 'remove' ? 'removed' : 'evicted',
		];
		$this->effects[$this->nextEffectSeq++] = $effect;
		foreach ($this->effects as $seq => $item) {
			if ($item['type'] === 'mark_coverage' && in_array($target, $item['refs'], true)) {
				unset($this->effects[$seq]);
			}
		}
		$this->roundCoverageMarks = array_values(array_filter(
			$this->roundCoverageMarks,
			function (array $mark) use ($target): bool {
				if ($mark['owner'] !== null && $this->canonical($mark['owner']) === $target) {
					return false;
				}
				foreach ($mark['values'] as $v) {
					if ($v instanceof ValueRef && $this->canonical($v->record) === $target) {
						return false;
					}
				}

				return true;
			},
		));
	}

	/** @internal */
	public function invalidateCollection(CollectionInterface $collection): void
	{
		$this->effects[$this->nextEffectSeq++] = ['type' => 'invalidate_collection', 'col' => $collection];
	}

	/** @internal @param list<string> $columns @param list<int|string> $values */
	public function invalidateSlice(CollectionInterface $collection, array $columns, array $values): void
	{
		$this->effects[$this->nextEffectSeq++] = ['type' => 'invalidate_slice', 'col' => $collection, 'sliceCols' => $columns, 'sliceVals' => $values];
	}

	/** @internal @return list<array{type: 'ingest', record: Record, values: array<string, mixed>}|array{type: 'remove', record: Record}|array{type: 'evict', record: Record, fields: array<string, mixed>, confirmed: array<string, mixed>}|array{type: 'invalidate_collection', col: CollectionInterface}|array{type: 'invalidate_slice', col: CollectionInterface, sliceCols: list<string>, sliceVals: list<int|string>}|array{type: 'invalidate_fields', col: CollectionInterface, fields: list<string>}|array{type: 'mark_coverage', col: CollectionInterface, sliceCols: list<string>, sliceVals: list<int|string>, coverage: RelationCoverage, refs: list<Record>}> */
	public function stagedEffects(): array
	{
		return array_values($this->effects);
	}

	/** @internal @return array<int, Record> Provisional record object ID => canonical record. */
	public function recordAliases(): array
	{
		return $this->aliases;
	}

	/** @internal Discard staged state after rollback or publication while keeping outcomes for hooks. */
	public function clearStagedState(): void
	{
		$this->changes = [];
		$this->aliases = [];
		$this->effects = [];
		$this->nextEffectSeq = 0;
		$this->roundCoverageMarks = [];
		$this->mustInsert = [];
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
		$target = $this->canonical($record);
		if ($target->hasKey()) {
			return $target->key();
		}
		$pk = collectionPrimaryKey($target->collection);
		$tuple = $pk === [] ? null : extractKeyTuple($pk, $this->fields($target));

		return $tuple === null ? null : $target->collection->getKeyFromRecord(array_combine($pk, $tuple));
	}

	/** Valor provisório observado na execução (distingue NULL observado de campo ausente ou mascarado). */
	public function provisionalField(Record $record, string $field, bool &$found = false): mixed
	{
		$found = false;
		$target = $this->canonical($record);
		$entry = $this->changes[spl_object_id($target->collection)][spl_object_id($target)] ?? null;
		if ($entry === null || $entry['state'] === 'removed' || $entry['state'] === 'evicted'
			|| ! array_key_exists($field, $entry['observed'])) {
			return null;
		}
		$found = true;

		return $entry['observed'][$field];
	}

	/** Resolves a provisional ignored-insert record to its canonical record in this attempt. */
	public function canonical(Record $record): Record
	{
		while (isset($this->aliases[spl_object_id($record)])) {
			$record = $this->aliases[spl_object_id($record)];
		}

		return $record;
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, true> $masked
	 */
	private function stageIngest(Record $record, array $values, bool $created, bool $checkCollision, array $masked): void
	{
		$record = $this->canonical($record);
		$collection = $record->collection;
		if ($checkCollision) {
			foreach ($collection->getUniqueKeys() as $key) {
				$tuple = extractKeyTuple($key, $values);
				if ($tuple === null) {
					continue;
				}
				$existing = $this->findUnique($collection, $key, $tuple);
				if ($existing !== null && $existing !== $record) {
					throw new RuntimeException(
						"Identity collision on '{$collection->getName()}': inserted key already exists in RecordStore for another Record.",
					);
				}
			}
		}

		$colId = spl_object_id($collection);
		$oid = spl_object_id($record);
		$previous = $this->changes[$colId][$oid] ?? null;
		$alive = $previous !== null && ($previous['state'] === 'created' || $previous['state'] === 'updated');
		$this->changes[$colId][$oid] = [
			'record' => $record,
			'observed' => array_diff_key(array_replace($alive ? $previous['observed'] : [], $values), $masked),
			'masked' => array_diff_key(($alive ? $previous['masked'] : []) + $masked, $values),
			'state' => $created || ($alive && $previous['state'] === 'created') ? 'created' : 'updated',
		];
		$this->effects[$this->nextEffectSeq++] = ['type' => 'ingest', 'record' => $record, 'values' => $values];
	}

	/** @return array{0: array<string, mixed>, 1: array<string, true>} */
	private function deriveObserved(Outcome $outcome): array
	{
		$values = [];
		$masked = [];
		foreach ($outcome->command->values->all() as $field => $val) {
			if ($val instanceof ValueRef) {
				$masked[$field] = true;
			} else {
				$values[$field] = $val;
			}
		}
		foreach ([$outcome->firstRow() ?? [], $outcome->generatedKey?->getValues() ?? []] as $overlay) {
			foreach ($overlay as $field => $val) {
				unset($masked[$field]);
				$values[$field] = $val;
			}
		}

		return [$values, $masked];
	}

	/**
	 * @param list<string> $fields
	 * @param list<int|string> $values
	 */
	private function sliceCoverageOverride(CollectionInterface $collection, array $fields, array $values): ?RelationCoverage
	{
		$spec = specKey($fields);
		$encoded = RecordStore::encodeTuple($values);
		$override = null;
		foreach ($this->effects as $effect) {
			if ($effect['type'] === 'invalidate_collection' && $effect['col'] === $collection) {
				$override = RelationCoverage::Unknown;
			} elseif ($effect['type'] === 'invalidate_fields' && $effect['col'] === $collection
				&& array_intersect($fields, $effect['fields']) !== []) {
				$override = RelationCoverage::Unknown;
			} elseif ($effect['type'] === 'invalidate_slice' && $effect['col'] === $collection
				&& specKey($effect['sliceCols']) === $spec
				&& RecordStore::encodeTuple($effect['sliceVals']) === $encoded) {
				$override = RelationCoverage::Unknown;
			} elseif ($effect['type'] === 'mark_coverage' && $effect['col'] === $collection
				&& specKey($effect['sliceCols']) === $spec
				&& RecordStore::encodeTuple($effect['sliceVals']) === $encoded) {
				$override = $effect['coverage'];
			} elseif ($effect['type'] === 'evict' && $effect['record']->collection === $collection) {
				foreach ([$effect['fields'], $effect['confirmed']] as $candidateFields) {
					$tuple = extractKeyTuple($fields, $candidateFields);
					if ($tuple !== null && RecordStore::encodeTuple($tuple) === $encoded) {
						$override = RelationCoverage::Unknown;

						break;
					}
				}
			}
		}

		return $override;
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
			$v = $this->resolvePendingValue($values[$c]);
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
				if (! array_key_exists($c, $a) || ! array_key_exists($c, $b) || ! $this->valuesMatch($a[$c], $b[$c], identity: true)) {
					continue 2;
				}
			}

			return true;
		}

		return false;
	}

	private function valuesMatch(mixed $a, mixed $b, bool $identity): bool
	{
		$a = $this->resolvePendingValue($a);
		$b = $this->resolvePendingValue($b);
		if ($a instanceof ValueRef || $b instanceof ValueRef) {
			return $a instanceof ValueRef && $b instanceof ValueRef
				&& $a->fieldName() === $b->fieldName()
				&& $this->canonical($a->record) === $this->canonical($b->record);
		}

		return $identity ? (is_int($a) || is_string($a)) && $a === $b : fieldValuesEqual($a, $b);
	}

	/**
	 * Resolves mutable (unfrozen) commands and then applied/confirmed fields() (never unapplied frozen commands).
	 *
	 * @param array<string, true> $visiting
	 */
	private function resolvePendingValue(mixed $value, array $visiting = []): mixed
	{
		if (! $value instanceof ValueRef) {
			return $value;
		}
		$record = $this->canonical($value->record);
		$field = $value->fieldName();
		$key = spl_object_id($record) . ':' . $field;
		if (isset($visiting[$key])) {
			return $value;
		}
		$visiting[$key] = true;

		for ($i = count($this->commands) - 1; $i >= 0; $i--) {
			$cmd = $this->commands[$i];
			$cmdRecord = $cmd->record();
			if ($cmd->isFrozen() || $cmdRecord === null || $this->canonical($cmdRecord) !== $record || ! $cmd->values->has($field)
				|| ($cmd->kind !== ChangeOperation::Create && $cmd->kind !== ChangeOperation::Update)) {
				continue;
			}
			$candidate = $cmd->values->get($field);
			// NULL on a CREATE is a placeholder for a generated key; preserve record identity until execution.
			if ($cmd->kind === ChangeOperation::Create && $candidate === null) {
				return $value;
			}

			return $candidate instanceof ValueRef ? $this->resolvePendingValue($candidate, $visiting) : $candidate;
		}

		$fields = $this->fields($record);

		return array_key_exists($field, $fields) ? $fields[$field] : $value;
	}
}
