<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use function array_filter;
use function array_key_exists;
use function array_values;
use Closure;
use function count;
use DateTimeImmutable;
use InvalidArgumentException;
use function is_array;
use function is_object;
use LogicException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Behavior\Behavior;
use ON\Data\ORM\Execution\FlushExecutor;
use ON\Data\ORM\Hook\CollectionHooks;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\HookDispatcher;
use ON\Data\ORM\Hook\HookPoint;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\Hooks;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\NestedCreations;
use ON\Data\ORM\Reconciliation\PublishedRecordChanges;
use ON\Data\ORM\Reconciliation\Reconciler;
use ON\Data\ORM\Reconciliation\ReconciliationReport;
use ON\Data\ORM\Relation\RelationDispatcher;
use ON\Data\ORM\Relation\RelationMetadataResolver;
use function ON\Data\ORM\Relation\relationOwnerCollection;
use ON\Data\ORM\Representation\ProjectionTracker;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Representation\TrackedRepresentation;
use ON\Data\ORM\Representation\WritableProjectionHydrator;
use function ON\Data\ORM\Support\collectionPrimaryKey;
use ON\Data\ORM\Sync\PendingReplacement;
use ON\Data\ORM\Sync\Synchronizer;
use ON\Data\ORM\Sync\SyncObservationSnapshot;
use ON\Data\ORM\Write\BulkBuilder;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\EntityRef;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\PendingBulkWrite;
use ON\Data\ORM\Write\RelationHandle;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\WriteIntent;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordRead;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SchemaFields;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use RuntimeException;
use function sprintf;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Sessão integrada vinculada a um único Registry:
 * - 1 RecordStore por sessão + baselines independentes por DTO (WeakMap);
 * - Rejeita definições estrangeiras (de outro Registry) e resolve metadados pela definição lógica;
 * - Captura atômica do lote único de pendências em flush(), materializando ChangeSets só no Synchronizer;
 * - Em rollback/falha, libera intenções e preserva pendências/baselines para retry limpo;
 * - Em sucesso, um flush imediato não repete as operações confirmadas.
 */
final class Session implements Hooks, WritableResultHandler
{
	private readonly RecordStore $records;
	public readonly ProjectionTracker $representations;
	public readonly ServiceResolverInterface $services;
	public readonly HookRegistry $hooks;
	private readonly FlushExecutor $executor;
	private readonly Execution $execution;

	private ?Registry $registry;
	private readonly Reconciler $reconciler;
	private readonly WritableProjectionHydrator $hydrator;
	private ReconciliationReport $lastReconciliation;

	/**
	 * Cache por sessão de SchemaFields::defaultSchema($definition) (1 schema padrão por definição).
	 * Não é global/estático pois RepresentationSchema é mutável (addField/markReadOnly).
	 *
	 * @var WeakMap<CollectionInterface, RepresentationSchema>
	 */
	private WeakMap $defaultSchemas;

	/**
	 * Lote único de pendências da sessão (capturado atomicamente em flush() para isolar trabalho posterior):
	 * - WriteIntent (create/update)
	 * - PendingBulkWrite (bulk update/delete)
	 * - Record (remoção individual)
	 * - PendingReplacement|array{owner: Record, change: RelationLink} (relação explícita)
	 *
	 * @var list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}>
	 */
	private array $pending = [];

	private bool $flushInProgress = false;

	/** Marcado somente se publish/reconciliação interna falhar APÓS commit (impede replay de escritas/diffs). */
	private bool $reconciliationCorrupted = false;

	private readonly Database $database;
	private readonly ConversionGateway $gateway;

	/** @var WeakMap<Record, WeakMap<WriteIntent, true>>|null */
	private ?WeakMap $pendingObjects = null;
	private readonly QueryExecutorInterface $queryExecutor;
	private readonly SessionAccess $access;

	public function __construct(
		Database $connection,
		?Registry $registry = null,
		?RecordStore $records = null,
		?HookRegistry $hooks = null,
		?ServiceResolverInterface $services = null,
		?QueryExecutorInterface $queryExecutor = null,
		private readonly ?ScopeContext $scopeContext = null,
		?Execution $execution = null,
		?ConversionGateway $gateway = null,
	) {
		$this->database = $connection;
		$this->gateway = $gateway ?? ConversionGateway::createDefault();

		$this->registry = $registry;
		$this->records = $records ?? new RecordStore();
		$this->representations = new ProjectionTracker($this->records);
		$this->services = $services ?? $execution?->services ?? new SimpleServiceResolver();
		$this->hooks = $hooks ?? new HookRegistry();
		$this->execution = $execution ?? new Execution($this->services);
		$this->access = new SessionAccess($this->database, $scopeContext ?? ScopeContext::empty(), $this->execution, $this->gateway);
		$this->executor = new FlushExecutor(
			$this->database,
			$this->access,
			$this->gateway,
			$this->execution->behaviors,
		);
		$this->reconciler = new Reconciler($this->gateway, $this->services);
		$this->lastReconciliation = ReconciliationReport::empty();
		$this->hydrator = new WritableProjectionHydrator($this, $this->gateway);
		$this->defaultSchemas = new WeakMap();
		$this->queryExecutor = $queryExecutor ?? new SelectExecutor($this->database, $this->gateway);
	}

	public function database(): Database
	{
		return $this->database;
	}

	public function registry(): ?Registry
	{
		return $this->registry;
	}

	/** Relatório da última reconciliação executada por flush() (vazio quando completa ou sem escrita). */
	public function lastReconciliation(): ReconciliationReport
	{
		return $this->lastReconciliation;
	}

	/**
	 * @internal Vincula esta sessão ao Registry da coleção (inferido no 1º uso se não passado no construtor)
	 * e recusa qualquer definição estrangeira de outro Registry.
	 */
	public function bindCollection(CollectionInterface $collection): CollectionInterface
	{
		$colRegistry = $collection->getRegistry();
		if ($this->registry === null) {
			$this->registry = $colRegistry;

			return $collection;
		}

		if ($colRegistry !== $this->registry) {
			throw new InvalidArgumentException(sprintf(
				"Collection '%s' belongs to a different Registry than this Session.",
				$collection->getName(),
			));
		}

		return $collection;
	}

	/** Cria uma SelectQuery (para projeções writable(), JOINs relacionais e expressões). */
	public function query(CollectionInterface $collection): SelectQuery
	{
		$this->bindCollection($collection);

		return new SelectQuery(
			$collection,
			$this->queryExecutor,
			gateway: $this->gateway,
			scopeContext: $this->scopeContext,
			execution: $this->execution,
			services: $this->services,
		);
	}

	/** @internal */
	public function snapshotBulkFilter(SelectQuery $query): SelectQuery
	{
		return $query->snapshotFilter($this->scopeContext, $this->execution);
	}

	/** @internal Physical predicates do not carry logical field permissions. */
	public function assertPhysicalFilterAllowed(): void
	{
		if ($this->execution->authorize) {
			$this->access->deny();
		}
	}

	public function prepare(SelectQuery $query): RepresentationSchema
	{
		$this->records->assertCanPublishRead();
		$from = $query->getFrom();
		if ($from instanceof CollectionInterface) {
			$this->bindCollection($from);
		}

		return $query->projection();
	}

	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rows,
		array $observations = [],
	): void {
		$schema->assertWritable();
		$this->bindCollection($schema->getCollection());
		$this->records->atomic(function () use ($rows, $schema, $observations): void {
			$read = null;
			foreach ($rows as $index => $row) {
				if (! (($row->sources[$schema->getRepresentedSourceKey()] ?? null) instanceof Record)) {
					$read ??= new RecordRead($this->records, $this->registry);
					$rows[$index] = $row->resolve($read, $schema);
				}
			}
			foreach ($observations as $observation) {
				$read ??= new RecordRead($this->records, $this->registry);
				$read->observe($observation);
			}
			foreach ($rows as $row) {
				$this->hydrator->attach($schema, $row);
			}
		});
	}

	public function attach(
		RepresentationSchema $schema,
		array $objects,
		WeakMap $bindings,
	): void {
		$schema->assertWritable();
		$this->bindCollection($schema->getCollection());
		$this->records->atomic(function () use ($schema, $objects, $bindings): void {
			$this->hydrator->attachBound($schema, $objects, $bindings);
		});
	}

	/**
	 * Adoção pública (spec v0.3 §2.2): vincula objeto externo por identidade no RecordStore
	 * sem importar atributos externos como confirmados e sem inferir UPDATE por PK.
	 * Disponível quando não há escritas de flush aguardando publicação.
	 *
	 * @param Key|array<string, mixed>|int|string|null $identity
	 */
	public function adopt(
		object $representation,
		RepresentationSchema $schema,
		Key|array|int|string|null $identity = null,
	): static {
		$schema->assertWritable();
		$colDef = $this->bindCollection($schema->getCollection());
		$normalizedKey = $identity !== null ? self::normalizeKey($colDef, $identity) : null;
		$this->hydrator->adopt($representation, $schema, $normalizedKey);

		return $this;
	}

	public function records(): RecordStore
	{
		return $this->records;
	}

	public function on(HookPoint $point, Closure $handler): static
	{
		$this->hooks->on($point, $handler);

		return $this;
	}

	public function use(Behavior $behavior): static
	{
		$this->hooks->use($behavior);

		return $this;
	}

	public function forCollection(CollectionInterface|string $collection): CollectionHooks
	{
		if ($collection instanceof CollectionInterface) {
			$this->bindCollection($collection);
		}

		return $this->hooks->forCollection($collection);
	}

	/**
	 * Identifica um registro por chave simples (10), composta (['tenant_id' => 1, 'id' => 10]) ou Key.
	 * Returns an opaque EntityRef.
	 * Durante flush, uma chave reservada por escrita ainda não publicada pertence à intenção original.
	 *
	 * @param Key|array<string, mixed>|int|string $identity
	 */
	public function identify(CollectionInterface $collection, Key|array|int|string $identity): EntityRef
	{
		$this->bindCollection($collection);
		$key = self::normalizeKey($collection, $identity);

		return new EntityRef($this->records->identify($key), $this);
	}

	/**
	 * Inicia escrita coletiva sobre uma coleção ou consulta lógica.
	 * Os critérios são capturados no momento da chamada terminal (update/delete).
	 */
	public function bulk(CollectionInterface|SelectQuery $target): BulkBuilder
	{
		if ($target instanceof CollectionInterface) {
			$this->bindCollection($target);
		} elseif ($target->getFrom() instanceof CollectionInterface) {
			$this->bindCollection($target->getFrom());
		}

		return new BulkBuilder($this, $target, $this->gateway);
	}

	/**
	 * Handle fluente de relação: $session->relation($user, 'posts')->attach($post) / detach / replace / set / clear.
	 */
	public function relation(object $owner, string $relation): RelationHandle
	{
		return new RelationHandle($this, $owner, $relation);
	}

	/**
	 * API pública fluente dados-primeiro:
	 *   $session->create(['title' => 'Novo post'], $posts) -> WriteIntent
	 *   $session->create($dto, $postsOrSchema)             -> WriteIntent
	 *
	 * Guarda a intenção com dados/DTO, Record estável e definição/schema (sem ChangeSet prévio).
	 * Os valores do DTO são lidos no início da sincronização de cada tentativa (inclusive após rollback).
	 *
	 * @param array<string, mixed>|object $data
	 */
	public function create(
		array|object $data,
		CollectionInterface|RepresentationSchema $target,
	): WriteIntent {
		$schema = $target instanceof RepresentationSchema ? $target : null;
		if ($schema !== null) {
			$schema->assertWritable();
			$col = $this->bindCollection($schema->getCollection());
		} else {
			$col = $this->bindCollection($target);
		}

		$initialKey = is_array($data)
			? self::extractFullPrimaryKey($col, $this->extractRootDataValues($data, $schema, $col))
			: null;
		$record = new Record($col);

		$intent = new WriteIntent($this, $col, ChangeOperation::Create, $data, $record, $this->gateway, $schema, $initialKey);
		$this->indexPendingObject($intent);
		$this->pending[] = $intent;

		return $intent;
	}

	/**
	 * API pública fluente dados-primeiro para atualização:
	 *   $session->update(['title' => 'Editado'], $posts)->identity(10);
	 *   $session->update($dto, $schema)->identity(['tenant_id' => 1, 'id' => 10]);
	 *   $session->update($trackedDto);
	 *
	 * Update sem PK e sem ->identity() falha explicitamente antes da execução.
	 *
	 * @param array<string, mixed>|object $data
	 */
	public function update(
		array|object $data,
		CollectionInterface|RepresentationSchema|null $target = null,
	): WriteIntent {
		$schema = $target instanceof RepresentationSchema ? $target : null;
		if ($schema !== null) {
			$schema->assertWritable();
		}

		if ($target === null) {
			if (! is_object($data)) {
				throw new InvalidArgumentException('Session::update($array, $collection) requires a collection or RepresentationSchema.');
			}
			$tracked = $this->representations->trackedOf($data)
				?? throw new InvalidArgumentException('Untracked DTO requires a collection or RepresentationSchema in Session::update().');
			$rec = $tracked->rootRecord();
			$col = $this->bindCollection($rec->collection);
			$initialKey = $rec->hasKey() ? $rec->key() : null;
			$intent = new WriteIntent(
				$this,
				$col,
				ChangeOperation::Update,
				$data,
				$rec,
				$this->gateway,
				$tracked->schema,
				$initialKey,
				$tracked,
			);
			$this->pending[] = $intent;

			return $intent;
		}

		$col = $this->bindCollection($schema !== null ? $schema->getCollection() : $target);

		// Extrai PK se já presente nos dados raiz (rejeita se depois ->identity() divergir!).
		$raw = $this->extractRootDataValues($data, $schema, $col);
		$initialKey = self::extractFullPrimaryKey($col, $raw);
		$intent = new WriteIntent($this, $col, ChangeOperation::Update, $data, null, $this->gateway, $schema, $initialKey);
		if ($initialKey !== null) {
			$intent->identity($initialKey);
		}
		$this->pending[] = $intent;

		return $intent;
	}

	/**
	 * @internal Remove a intenção cancelada; se for criação cancelada ($canceledCreatedRecord !== null),
	 * descarta também deletes e relações pendentes que dependem desse Record novo (incluindo replace inteiro),
	 * preservando escritas independentes sobre registros existentes.
	 */
	public function cancelPendingIntent(WriteIntent $intent, ?Record $canceledCreatedRecord = null): void
	{
		$this->pending = array_values(array_filter(
			$this->pending,
			static function (WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array $item) use ($intent, $canceledCreatedRecord): bool {
				if ($item === $intent) {
					return false;
				}
				if ($canceledCreatedRecord === null) {
					return true;
				}
				if ($item instanceof Record) {
					return $item !== $canceledCreatedRecord;
				}
				if ($item instanceof PendingReplacement) {
					return ! $item->references($canceledCreatedRecord);
				}

				return ! is_array($item) || ($item['owner'] !== $canceledCreatedRecord && $item['change']->target !== $canceledCreatedRecord);
			},
		));
	}

	/** @internal Index object writes without retaining completed or cancelled intents. */
	public function indexPendingObject(WriteIntent $intent): void
	{
		if ($intent->targetObject() === null || $intent->isTrackedDtoUpdate()) {
			return;
		}
		$record = $intent->internalRecord();
		$this->pendingObjects ??= new WeakMap();
		$this->pendingObjects[$record] ??= new WeakMap();
		$this->pendingObjects[$record][$intent] = true;
	}

	/** @internal */
	public function addPendingBulk(PendingBulkWrite $bulk): void
	{
		$this->pending[] = $bulk;
	}

	/** Agenda remoção individual de um EntityRef, WriteIntent válido, DTO rastreado ou Record. */
	/**
	 * @internal Submit a keyed operation claimed by a registered behavior.
	 * @param Key|array<string, mixed>|int|string $key
	 * @param array<string, mixed> $values
	 */
	public function perform(CollectionInterface $collection, UnitEnum $permission, Key|array|int|string $key, array $values = []): void
	{
		$collection = $this->bindCollection($collection);
		$operation = $this->access->operationFor($collection, $permission);
		$record = $this->resolveRecord($this->identify($collection, $key));
		$change = ChangeSet::forPermission($record, $operation, $permission)->set($values);
		$change->freeze();
		$this->pending[] = $change;
	}

	/** Agenda remo??o individual de um EntityRef, WriteIntent v?lido, DTO rastreado ou Record. */
	public function delete(object $target): void
	{
		$this->pending[] = $this->resolveRecord($target);
	}

	/**
	 * Ingere linha confirmada do banco na RecordStore e, se $dto for fornecido, rastreia sua projeção
	 * com RepresentationSchema compartilhado.
	 * Enquanto houver escritas de flush aguardando publicação, aceita apenas valores já confirmados no Record.
	 *
	 * @param array<string, mixed> $row
	 */
	public function load(CollectionInterface $collection, array $row, ?object $dto = null, ?RepresentationSchema $schema = null): Record
	{
		if ($dto !== null) {
			$schema?->assertWritable();
		}
		$this->bindCollection($collection);
		foreach ($row as $name => $_) {
			if (! $collection->hasField($name)) {
				throw new InvalidArgumentException("Unknown field '{$collection->getName()}.{$name}'.");
			}
		}
		$fields = $collection->fieldAliases()->expandValues($row);
		$record = $this->records->ingest($collection, $fields);
		if ($dto !== null) {
			$resolvedSchema = $schema ?? $this->defaultSchemaFor($collection);
			$this->trackConfirmedProjection($dto, $record, $fields, $resolvedSchema);
		}

		return $record;
	}

	/**
	 * Carrega relação na RecordStore via RelationDispatcher e opcionalmente registra baseline no DTO.
	 * Disponível quando não há escritas de flush aguardando publicação.
	 *
	 * @param list<int|string> $ownerKeyValues
	 * @return list<Record>
	 */
	public function loadRelation(
		RelationInterface $relation,
		array $ownerKeyValues,
		?object $ownerDto = null,
		?RelationCoverage $dtoCoverage = null,
		bool $filtered = false,
		?string $orderSpec = null,
	): array {
		$this->records->assertCanPublishRead();
		$this->bindCollection(relationOwnerCollection($relation));
		$this->bindCollection(RelationTarget::requireFixed($relation)->getCollection());

		$ownerRecord = $ownerDto === null ? null : $this->representations->recordOf($ownerDto);
		if ($ownerDto !== null && $ownerRecord === null) {
			throw new RuntimeException('Owner DTO must be tracked before calling loadRelation().');
		}
		if ($ownerRecord !== null && $ownerRecord->collection !== relationOwnerCollection($relation)) {
			throw new RuntimeException('Owner DTO belongs to a different collection.');
		}
		['members' => $loaded, 'coverage' => $observed] = RelationDispatcher::loadInto(
			$relation,
			$ownerKeyValues,
			$this->query(relationOwnerCollection($relation)),
			$ownerRecord,
			$this->records,
		);

		if ($ownerDto !== null) {
			$coverage = $filtered ? RelationCoverage::Partial : $observed;
			if ($dtoCoverage !== null && $dtoCoverage !== RelationCoverage::Full) {
				$coverage = $dtoCoverage;
			}
			$trackedOwner = $this->representations->trackedOf($ownerDto);
			$storesRecords = $trackedOwner === null || ! $trackedOwner->schema->hasRelation($relation->getName());
			$this->representations->trackRelation(
				$ownerDto,
				$relation->getName(),
				$coverage,
				$loaded,
				singular: $relation->getCardinality() === RelationCardinality::SINGLE,
				filtered: $filtered,
				orderSpec: $orderSpec,
				storesRecords: $storesRecords,
			);
		}

		return $loaded;
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function navigate(RelationInterface $relation, Record $owner): array
	{
		$this->bindCollection(relationOwnerCollection($relation));
		$this->bindCollection($owner->collection);
		if ($relation instanceof FixedTargetRelationInterface) {
			$this->bindCollection($relation->getCollection());
		}

		return RelationDispatcher::navigate($relation, $owner, $this->records, $this->services);
	}

	public function ignore(object $dto): void
	{
		$this->representations->ignore($dto);
	}

	/**
	 * Valida sessão, coleção e cardinalidade de TODOS os alvos antes de agendar (zero aplicação parcial).
	 *
	 * @internal
	 * @param list<object|int|string|array<string, mixed>> $targets
	 */
	public function attachAll(object $owner, string $relation, array $targets): static
	{
		if ($targets === []) {
			throw new InvalidArgumentException("attach() on relation '{$relation}' requires at least one target.");
		}
		$ownerRec = $this->resolveRecord($owner);
		$relDef = $this->resolveWritableRelation($ownerRec, $relation);
		if ($relDef->getCardinality() === RelationCardinality::SINGLE && count($targets) > 1) {
			throw new InvalidArgumentException("Singular relation '{$relation}' cannot attach multiple targets.");
		}

		$resolved = [];
		foreach ($targets as $target) {
			$resolved[] = $this->resolveRelationTarget($relDef, $target);
		}
		foreach ($resolved as $targetRec) {
			$this->pending[] = ['owner' => $ownerRec, 'change' => new RelationLink($relation, 'link', $targetRec, Origin::User)];
		}

		return $this;
	}

	/**
	 * Valida sessão e coleção de TODOS os alvos antes de agendar (zero aplicação parcial).
	 *
	 * @internal
	 * @param list<object|int|string|array<string, mixed>> $targets
	 */
	public function detachAll(object $owner, string $relation, array $targets): static
	{
		if ($targets === []) {
			throw new InvalidArgumentException("detach() on relation '{$relation}' requires at least one target.");
		}
		$ownerRec = $this->resolveRecord($owner);
		$relDef = $this->resolveWritableRelation($ownerRec, $relation);

		$resolved = [];
		foreach ($targets as $target) {
			$record = $this->resolveRelationTarget($relDef, $target);
			$occurrence = is_object($target) ? $this->representations->trackedOf($target)?->occurrence : null;
			$resolved[] = new RelationLink($relation, 'unlink', $record, Origin::User, $occurrence);
		}
		foreach ($resolved as $change) {
			$this->pending[] = ['owner' => $ownerRec, 'change' => $change];
		}

		return $this;
	}

	/** @param list<object|int|string|array<string, mixed>> $targets */
	public function replace(object $owner, string $relation, array $targets): static
	{
		$ownerRec = $this->resolveRecord($owner);
		$relDef = $this->resolveWritableRelation($ownerRec, $relation);
		if ($relDef->getCardinality() === RelationCardinality::SINGLE && count($targets) > 1) {
			throw new InvalidArgumentException("Singular relation '{$relation}' cannot replace with multiple targets.");
		}

		$resolved = [];
		foreach ($targets as $t) {
			$resolved[] = $this->resolveRelationTarget($relDef, $t);
		}
		$this->pending[] = new PendingReplacement(
			$ownerRec,
			$relDef,
			$resolved,
			$this->representations,
			new RepresentationReader($this->gateway),
			$this->pendingObjects[$ownerRec] ?? [],
		);

		return $this;
	}

	/**
	 * @internal Usado por RelationHandle::set(): exige relação singular, mesma sessão e coleção alvo correta.
	 * @param object|int|string|array<string, mixed> $target
	 */
	public function setSingularRelation(object $owner, string $relation, object|int|string|array $target): void
	{
		$ownerRec = $this->resolveRecord($owner);
		$relDef = $this->resolveWritableRelation($ownerRec, $relation);
		if ($relDef->getCardinality() !== RelationCardinality::SINGLE) {
			throw new InvalidArgumentException("RelationHandle::set() is only valid for singular relations; '{$relation}' is to-many.");
		}
		$targetRec = $this->resolveRelationTarget($relDef, $target);
		$this->pending[] = ['owner' => $ownerRec, 'change' => new RelationLink($relation, 'link', $targetRec, Origin::User)];
	}

	/** @internal Usado por RelationHandle::clear(). */
	public function clearRelation(object $owner, string $relation): void
	{
		$ownerRec = $this->resolveRecord($owner);
		$definition = $this->resolveWritableRelation($ownerRec, $relation);
		if ($definition->getCardinality() === RelationCardinality::SINGLE) {
			// A corrected assignment must supersede its old dependency on retry.
			$this->pending = array_values(array_filter(
				$this->pending,
				static fn ($item): bool => $item instanceof PendingReplacement
					? $item->owner !== $ownerRec || $item->relation !== $definition
					: ! is_array($item)
						|| $item['owner'] !== $ownerRec
						|| $item['change']->relation !== $relation
						|| $item['change']->action === 'unlink',
			));
			if (! $ownerRec->hasKey()) {
				return;
			}
		}

		$this->replace($owner, $relation, []);
	}

	/**
	 * Executa o ciclo completo da tentativa:
	 * FlushHook::Before -> Sync -> SyncHook::After -> Plan -> Execute -> Reconcile.
	 */
	public function flush(?DateTimeImmutable $now = null, bool $forceRollback = false): bool
	{
		if ($this->executor->isIndeterminate()) {
			throw new LogicException('Transaction outcome is indeterminate. Verify the database and open a new Session.');
		}
		if ($this->reconciliationCorrupted) {
			throw new LogicException(
				'Session reconciliation failed after a previous commit; cannot flush again without risking replay. Open a new Session.',
			);
		}
		if ($this->flushInProgress) {
			throw new LogicException('A flush is already in progress on this Session.');
		}

		$this->records->assertCanFlush();
		$this->flushInProgress = true;

		try {
			return $this->flushAttempt($now, $forceRollback);
		} finally {
			$this->flushInProgress = false;
		}
	}

	private function flushAttempt(?DateTimeImmutable $now, bool $forceRollback): bool
	{
		$this->lastReconciliation = ReconciliationReport::empty();
		$attempt = new Attempt($now ?? new DateTimeImmutable(), $this->records, $this->access, $this->bindCollection(...));

		$runtime = null;
		$install = $this->execution->behaviors->writeHookInstaller(
			function () use (&$runtime): DataRuntime {
				return $runtime ??= DataRuntime::fromDatabase($this->database, $this->gateway, services: $this->services)
					->withoutBehaviors();
			},
			$this->execution->user,
		);
		$hooks = $this->hooks->forAttempt(function (string $name, HookRegistry $hooks) use ($install): array {
			$collection = $this->registry?->resolveCollection($name);

			return $collection === null ? [] : $install($collection, $hooks);
		});

		$stage = 'execution';
		/** @var list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $batch */
		$batch = [];
		$batchCaptured = false;
		$evidence = new SyncObservationSnapshot();
		$sync = new Synchronizer(resolveReference: $attempt->reference(...), gateway: $this->gateway);

		try {
			$this->executor->assertIdleConnection();

			$stage = 'before_flush';
			$beforeHandlers = $hooks->handlersFor(FlushHook::Before);
			HookDispatcher::dispatch($beforeHandlers, [$attempt->now()], $attempt);

			$stage = 'sync';
			// Captura única e atômica do lote desta tentativa, isolando qualquer escrita posterior.
			$batch = $this->pending;
			$this->pending = [];
			$batchCaptured = true;

			foreach ($batch as $item) {
				if ($item instanceof WriteIntent) {
					$item->markInFlight(true);
				}
			}

			$changeSets = $sync->synchronize(
				$this->representations,
				$batch,
				session: $this,
				observations: $evidence,
			);

			$nestedCreations = $this->execution->authorize && $evidence->discoveredDtos() !== []
				? new NestedCreations($changeSets, $evidence->discoveredDtos())
				: null;

			$syncCollections = [];
			foreach ($changeSets as $cs) {
				$attempt->participate($cs->collection());
				$syncCollections[] = $cs->collection()->getName();
			}

			foreach ($syncCollections as $name) {
				$hooks->installFor($name);
			}
			$syncHandlers = $hooks->handlersForAttempt(SyncHook::After, $syncCollections);
			HookDispatcher::dispatch($syncHandlers, [$changeSets], $attempt);

			if ($changeSets === []) {
				foreach ($batch as $item) {
					if ($item instanceof WriteIntent) {
						$item->markCommitted();
					}
				}
				$finishHandlers = $hooks->handlersForAttempt(FinishHook::Finished, $attempt->participatingCollections());
				HookDispatcher::dispatchBestEffort($finishHandlers, [false, null, $attempt->outcomes()], $attempt);

				return true;
			}

			$stage = 'planning';
			$attempt->plan($changeSets, $hooks, $this->services, $nestedCreations);
		} catch (Throwable $e) {
			// Falha pré-transação: libera intenções para correção, restaura o lote e dispara Failed + Finished.
			if ($batchCaptured) {
				$this->releasePendingBatch($batch);
			}
			$cols = $attempt->participatingCollections();
			HookDispatcher::dispatchBestEffort($hooks->handlersForAttempt(FailureHook::Failed, $cols), [$e, $stage, $attempt->outcomes()], $attempt);
			HookDispatcher::dispatchBestEffort($hooks->handlersForAttempt(FinishHook::Finished, $cols), [false, $e, $attempt->outcomes()], $attempt);

			throw $e;
		}

		return $this->executor->execute(
			$attempt,
			$forceRollback,
			$hooks,
			$this->services,
			validateWrites: fn (array $changes) => $this->reconciler->validateScalarWrites($this->representations, $evidence, $changes),
			onReconcile: function (PublishedRecordChanges $publication) use ($evidence): void {
				$this->lastReconciliation = $this->reconciler->reconcile(
					$this->representations,
					$this->records,
					$publication,
					$evidence,
				);
			},
			onCommitted: static function () use ($batch): void {
				foreach ($batch as $item) {
					if ($item instanceof WriteIntent) {
						$item->markCommitted();
					}
				}
			},
			onReconciliationFailed: function (Throwable $e): void {
				$this->reconciliationCorrupted = true;
			},
			onDiscarded: fn () => $this->releasePendingBatch($batch),
		);
	}

	/**
	 * @param list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $batch
	 */
	private function releasePendingBatch(array $batch): void
	{
		foreach ($batch as $item) {
			if ($item instanceof WriteIntent) {
				$item->markInFlight(false);
			}
		}
		$this->pending = [...$batch, ...$this->pending];
	}

	private function resolveRecord(object $target): Record
	{
		if ($target instanceof Record) {
			$this->bindCollection($target->collection);
			$record = $target;
		} elseif ($target instanceof EntityRef || $target instanceof WriteIntent) {
			if ($target->ownerSession() !== $this) {
				throw new InvalidArgumentException('EntityRef/WriteIntent belongs to a different Session.');
			}
			$record = $target->internalRecord();
		} else {
			$record = $this->representations->recordOf($target)
				?? throw new RuntimeException('Object is not a tracked representation in this Session.');
		}

		if ($record->isDeleted()) {
			throw new InvalidArgumentException('Cannot use a deleted record in this Session.');
		}

		return $record;
	}

	/** @param array<string, mixed> $fields Confirmed logical fields from this load only. */
	private function trackConfirmedProjection(
		object $dto,
		Record $record,
		array $fields,
		RepresentationSchema $schema,
	): void {
		$properties = (new RepresentationReader($this->gateway))->projectionValues($dto, $schema);
		$baseline = [];
		$observed = [];
		foreach ($schema->getSources() as $source) {
			if (! $source->isRepresented()) {
				continue;
			}
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				$name = $field->getFieldName();
				if (array_key_exists($name, $fields)) {
					$baseline[$path] = $fields[$name];
					if ($field->isPublic()) {
						$observed[$path] = [$source->getPathKey(), $name];
					}
				} elseif ($field->isPublic() && array_key_exists($path, $properties)) {
					$baseline[$path] = $properties[$path];
				}
			}
		}
		$this->representations->attach(
			$dto,
			new TrackedRepresentation(
				$schema,
				[$schema->getRepresentedSourceKey() => $record],
				$baseline,
				unselectedBaseline: TrackedRepresentation::captureUnselectedBaseline($schema, $properties),
			),
			$observed,
		);
	}

	/**
	 * @internal
	 * @param Key|array<string, mixed>|int|string $identity
	 */
	public static function normalizeKey(CollectionInterface $collection, Key|array|int|string $identity): Key
	{
		if (! $collection->hasPrimaryKey()) {
			throw new InvalidArgumentException("Collection '{$collection->getName()}' has no primary key defined.");
		}

		if ($identity instanceof Key && $identity->getCollection() !== $collection) {
			$source = $identity->getCollection();
			if ($source->getRegistry() !== $collection->getRegistry()) {
				throw new InvalidArgumentException("Key for '{$source->getName()}' belongs to a different Registry than collection '{$collection->getName()}'.");
			}

			throw new InvalidArgumentException("Key belongs to collection '{$source->getName()}', expected '{$collection->getName()}'.");
		}

		$key = $collection->getKey($identity);
		Record::assertSupportedKey($key);

		return $key;
	}

	private function resolveWritableRelation(Record $owner, string $relationName): RelationInterface
	{
		$this->bindCollection($owner->collection);
		if (! $owner->collection->hasRelation($relationName)) {
			throw new RuntimeException(sprintf(
				"Unknown relation '%s.%s'.",
				$owner->collection->getName(),
				$relationName,
			));
		}

		$rel = $owner->collection->getRelation($relationName);

		if (! RelationMetadataResolver::hasPlanner($rel)) {
			throw new RuntimeException(sprintf(
				"Relation '%s.%s' (%s) is read-only or has no registered persistence planner.",
				$owner->collection->getName(),
				$relationName,
				$rel::class,
			));
		}

		$this->bindCollection(RelationTarget::requireFixed($rel)->getCollection());

		return $rel;
	}

	/** @param object|int|string|array<string, mixed> $target */
	private function resolveRelationTarget(RelationInterface $relDef, object|int|string|array $target): Record
	{
		$targetCol = RelationTarget::requireFixed($relDef)->getCollection();
		if (is_object($target) && ! $target instanceof Key) {
			$rec = $this->resolveRecord($target);
			if ($rec->collection->getName() !== $targetCol->getName()) {
				throw new InvalidArgumentException(sprintf(
					"Relation '%s' expects target collection '%s', got '%s'.",
					$relDef->getName(),
					$targetCol->getName(),
					$rec->collection->getName(),
				));
			}

			return $rec;
		}

		$key = self::normalizeKey($targetCol, $target);

		return $this->records->identify($key);
	}

	/**
	 * @param array<string, mixed>|object $data
	 * @return array<string, mixed>
	 */
	private function extractRootDataValues(array|object $data, ?RepresentationSchema $schema, CollectionInterface $definition): array
	{
		$raw = (new RepresentationReader($this->gateway))->projectionValues($data, $schema);
		if ($schema === null) {
			return $raw;
		}

		return RepresentationReader::rootValues($schema, $raw);
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private static function extractFullPrimaryKey(
		CollectionInterface $collection,
		array $values,
	): ?Key {
		$pkCols = collectionPrimaryKey($collection);
		if ($pkCols === []) {
			return null;
		}
		$pkValues = [];
		foreach ($pkCols as $pkCol) {
			if (! array_key_exists($pkCol, $values) || $values[$pkCol] === null) {
				return null;
			}
			$pkValues[] = $values[$pkCol];
		}

		return self::normalizeKey($collection, $pkValues);
	}

	/**
	 * @internal Resolve o RepresentationSchema padrão por CollectionInterface nesta sessão,
	 * reutilizando diretamente ON\Data\Schema\SchemaFields::defaultSchema().
	 */
	public function defaultSchemaFor(CollectionInterface $definition): RepresentationSchema
	{
		return $this->defaultSchemas[$definition] ??= SchemaFields::defaultSchema($definition);
	}
}
