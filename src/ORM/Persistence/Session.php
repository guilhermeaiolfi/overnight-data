<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use function array_filter;
use function array_values;
use Closure;
use function count;
use DateTimeImmutable;
use InvalidArgumentException;
use function is_array;
use function is_object;
use LogicException;
use ON\Data\Behavior\FieldGenerators;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Behavior\BehaviorInterface;
use ON\Data\ORM\Execution\FlushExecutor;
use ON\Data\ORM\Hook\CollectionHooks;
use ON\Data\ORM\Hook\FailureHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\HookDispatcher;
use ON\Data\ORM\Hook\HookPointInterface;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Hook\TransactionQueryExecutor;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\NestedCreations;
use ON\Data\ORM\Reconciliation\PublishedRecordChanges;
use ON\Data\ORM\Reconciliation\Reconciler;
use ON\Data\ORM\Reconciliation\ReconciliationReport;
use ON\Data\ORM\Relation\RelationDispatcher;
use ON\Data\ORM\Relation\RelationMetadataResolver;
use ON\Data\ORM\Relation\RelationReadback;
use ON\Data\ORM\Representation\RepresentationAttacher;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\ORM\Support\FieldValues;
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
use ON\Data\Query\Result\WritableQuerySessionInterface;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use RuntimeException;
use function sprintf;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * Integrated session bound to a single Registry:
 * - One RecordStore per session plus immutable observations by DTO (WeakMap);
 * - Rejects foreign definitions (from another Registry) and resolves metadata by logical definition;
 * - Atomically captures the pending batch on flush(), materializing ChangeSets only in Synchronizer;
 * - On rollback/failure, releases intents and preserves pending work/baselines for clean retry;
 * - On success, an immediate second flush does not repeat committed operations.
 */
final class Session implements HooksInterface, WritableQuerySessionInterface
{
	public readonly RecordStore $recordStore;
	public readonly RepresentationTracker $representations;
	public readonly ServiceResolverInterface $services;
	public readonly HookRegistry $hooks;
	private readonly FlushExecutor $executor;
	private readonly Execution $execution;

	private ?Registry $registry;
	private readonly Reconciler $reconciler;
	private RepresentationAttacher $attacher;
	private ReconciliationReport $lastReconciliation;

	/**
	 * Per-session cache of RepresentationSchema::forDefaults($definition) (one default schema per definition).
	 * Not global/static because RepresentationSchema is mutable.
	 *
	 * @var WeakMap<CollectionInterface, RepresentationSchema>
	 */
	private WeakMap $defaultSchemas;

	/**
	 * Single pending batch for the session (captured atomically in flush() to isolate later writes):
	 * - WriteIntent (create/update)
	 * - PendingBulkWrite (bulk update/delete)
	 * - Record (individual delete)
	 * - PendingReplacement|array{owner: Record, change: RelationLink} (explicit relation)
	 *
	 * @var list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}>
	 */
	private array $pending = [];

	private bool $flushInProgress = false;
	private bool $batchCaptured = false;

	/** Set only if internal publish/reconciliation fails AFTER commit (prevents replaying writes/diffs). */
	private bool $reconciliationCorrupted = false;

	private readonly Database $database;
	private readonly ConversionGateway $gateway;

	/** @var WeakMap<object, WeakMap<WriteIntent, true>>|null */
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
		$this->recordStore = $records ?? new RecordStore();
		$this->representations = new RepresentationTracker();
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
		$this->attacher = new RepresentationAttacher($this->recordStore, $this->representations, $this->gateway, $this->bindCollection(...));
		$this->reconciler = new Reconciler($this->gateway, $this->services, $this->attacher, $this->recordStore);
		$this->lastReconciliation = ReconciliationReport::empty();
		$this->defaultSchemas = new WeakMap();
		$this->queryExecutor = $queryExecutor ?? new SelectExecutor($this->database, $this->gateway);
	}

	public function getDatabase(): Database
	{
		return $this->database;
	}

	public function getRegistry(): ?Registry
	{
		return $this->registry;
	}

	/** Report from the most recent reconciliation executed by flush() (empty when complete or read-only). */
	public function getLastReconciliation(): ReconciliationReport
	{
		return $this->lastReconciliation;
	}

	/**
	 * @internal Bind this session to the collection's Registry (inferred on first use if omitted from constructor)
	 * and reject foreign definitions from another Registry.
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

	/** Create a SelectQuery (for writable() projections, relational JOINs, and expressions). */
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

	public function assertWritable(RepresentationSchema $schema): void
	{
		$this->attacher->recordStore->assertUnlocked('Cannot publish reads to the Session while flush writes are unpublished.');
		$this->bindCollection($schema->getCollection());
	}

	public function track(WeakMap $bindings): void
	{
		// Include selected children even when their owner DTO omits the property.
		$views = iterator_to_array($bindings, false);
		$seen = $records = $slices = [];
		for ($i = 0; isset($views[$i]); ++$i) {
			$view = $views[$i];
			$id = spl_object_id($view);
			if (isset($seen[$id])) {
				continue;
			}
			$seen[$id] = true;
			foreach ($view->getSources() as $record) {
				$records[spl_object_id($record)] = $record;
			}
			$schema = $view->getSchema();
			$owner = $view->getRootRecord();
			foreach ($view->getRelations() as $path => $binding) {
				$children = $binding->getChildren();
				array_push($views, ...$children);
				$coverage = $binding->getCoverage();
				if ($coverage === RelationCoverage::Unknown || ! $schema->hasRelation($path)) {
					continue;
				}
				$nav = RelationDispatcher::keyNavigationPath($schema->getRelation($path)->getDefinition());
				if ($nav === [] || $nav[0]->referenceSide !== ReferenceSide::TARGET || ! $nav[0]->target->hasPrimaryKey()) {
					continue;
				}
				$tuple = $owner->getScalarTuple($nav[0]->keys->getLeftFields());
				if ($tuple === null) {
					continue;
				}
				$members = [];
				if (count($nav) === 1) {
					$members = $binding->getMembers();
				} else {
					foreach ($children as $child) {
						$occurrence = $child->getOccurrence();
						if ($occurrence !== null) {
							$members[] = $occurrence;
						}
					}
				}
				self::collectSlice(
					$slices,
					new RecordSlice($nav[0]->target, $nav[0]->keys->getRightFields(), $tuple),
					$coverage,
					$members,
				);
			}
		}

		$this->read(function () use ($bindings, $records, $slices): void {
			$this->mergeRecords($records, $slices);
			$this->attacher->attachQuery($bindings);
		});
	}

	/**
	 * @param array<string, array{slice: RecordSlice, coverage: RelationCoverage, members: array<array-key, Record>}> $slices
	 * @param list<Record> $members
	 */
	private static function collectSlice(array &$slices, RecordSlice $slice, RelationCoverage $coverage, array $members): void
	{
		$key = spl_object_id($slice->getCollection()) . "\0" . $slice->getSpec() . "\0" . $slice->getEncodedValues();
		if (! isset($slices[$key])) {
			$slices[$key] = ['slice' => $slice, 'coverage' => $coverage, 'members' => []];
		} elseif ($slices[$key]['coverage'] !== $coverage) {
			$slices[$key]['coverage'] = RelationCoverage::Partial;
		}
		foreach ($members as $member) {
			$slices[$key]['members'][$member->getIdentity()] = $member;
		}
	}

	/**
	 * @param iterable<Record> $records
	 * @param array<string, array{slice: RecordSlice, coverage: RelationCoverage, members: array<array-key, Record>}> $slices
	 */
	private function mergeRecords(iterable $records, array $slices): void
	{
		$store = $this->attacher->recordStore;
		foreach ($records as $record) {
			if (! $record->hasKey()) {
				continue;
			}
			$collection = $this->bindCollection($record->collection);
			$store->ingest($collection, $record->getFields(), $record);
		}
		foreach ($slices as ['slice' => $slice, 'coverage' => $coverage, 'members' => $members]) {
			$this->bindCollection($slice->getCollection());
			$store->reconcileRead($slice, $coverage, array_values($members));
		}
	}

	/**
	 * Public adoption API: bind an external object by identity in RecordStore
	 * without importing external attributes as confirmed and without inferring UPDATE by PK.
	 * Available when no flush writes are awaiting publication.
	 *
	 * @param Key|array<string, mixed>|int|string|float|bool|null $identity
	 */
	public function adopt(
		object $representation,
		RepresentationSchema $schema,
		Key|array|int|string|float|bool|null $identity = null,
	): static {
		$this->assertCanWrite();
		$schema->assertWritable();
		$colDef = $this->bindCollection($schema->getCollection());
		$normalizedKey = $identity !== null ? $this->normalizeKey($colDef, $identity) : null;
		$adopt = fn () => $this->attacher->adopt($representation, $schema, $normalizedKey);
		if (count($schema->getSources()) === 1 && $schema->getRelations() === []) {
			$adopt();
		} else {
			$this->read($adopt);
		}

		return $this;
	}

	/** Run a managed read against isolated rows and collect only its new or changed attachments. */
	public function read(Closure $operation): mixed
	{
		$this->assertCanWrite();
		$outer = $this->attacher;
		$pending = new RepresentationTracker($outer->tracker);
		$result = $outer->recordStore->transaction(function (RecordStore $store) use ($operation, $outer, $pending) {
			$this->attacher = new RepresentationAttacher($store, $pending, $this->gateway, $this->bindCollection(...));

			try {
				return $operation($store);
			} finally {
				$this->attacher = $outer;
			}
		});
		$outer->tracker->merge($pending);

		return $result;
	}

	public function on(HookPointInterface $point, Closure $handler): static
	{
		$this->hooks->on($point, $handler);

		return $this;
	}

	public function use(BehaviorInterface $behavior): static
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
	 * Identify a record by single key (10), composite key (['tenant_id' => 1, 'id' => 10]), or Key.
	 * Returns an opaque EntityRef.
	 * While RecordStore is locked, already-known identities resolve normally and unknown identities are rejected.
	 *
	 * @param Key|array<string, mixed>|int|string|float|bool $identity
	 */
	public function identify(CollectionInterface $collection, Key|array|int|string|float|bool $identity): EntityRef
	{
		$this->bindCollection($collection);
		$key = $this->normalizeKey($collection, $identity);

		return new EntityRef($this->attacher->recordStore->identify($key), $this);
	}

	/**
	 * Start a collective write over a collection or logical query.
	 * Criteria are captured at the terminal call (update/delete).
	 */
	public function bulk(CollectionInterface|SelectQuery $target): BulkBuilder
	{
		$this->assertCanWrite();
		if ($target instanceof CollectionInterface) {
			$this->bindCollection($target);
		} elseif ($target->getFrom() instanceof CollectionInterface) {
			$this->bindCollection($target->getFrom());
		}

		return new BulkBuilder($this, $target, $this->gateway);
	}

	/**
	 * Fluent relation handle: $session->relation($user, 'posts')->attach($post) / detach / replace / set / clear.
	 */
	public function relation(object $owner, string $relation): RelationHandle
	{
		$this->assertCanWrite();

		return new RelationHandle($this, $owner, $relation);
	}

	/**
	 * Data-first fluent public API:
	 *   $session->create(['title' => 'New post'], $posts) -> WriteIntent
	 *   $session->create($dto, $postsOrSchema)            -> WriteIntent
	 *
	 * Stores the intent with data/DTO, stable Record, and definition/schema (without a pre-built ChangeSet).
	 * DTO values are read at the start of synchronization on each attempt (including after rollback).
	 *
	 * @param array<string, mixed>|object $data
	 */
	public function create(
		array|object $data,
		CollectionInterface|RepresentationSchema $target,
	): WriteIntent {
		$this->assertCanWrite();
		$schema = $target instanceof RepresentationSchema ? $target : null;
		if ($schema !== null) {
			$schema->assertWritable();
			$col = $this->bindCollection($schema->getCollection());
		} else {
			$col = $this->bindCollection($target);
		}

		$intent = new WriteIntent($this, $col, ChangeOperation::Create, $data, new Record($col), $this->gateway, $schema);
		$this->indexPendingObject($intent);
		$this->pending[] = $intent;

		return $intent;
	}

	/**
	 * Data-first fluent public API for updates:
	 *   $session->update(['title' => 'Edited'], $posts)->identity(10);
	 *   $session->update($dto, $schema)->identity(['tenant_id' => 1, 'id' => 10]);
	 *   $session->update($trackedDto);
	 *
	 * An update without a PK and without ->identity() fails explicitly before execution.
	 *
	 * @param array<string, mixed>|object $data
	 */
	public function update(
		array|object $data,
		CollectionInterface|RepresentationSchema|null $target = null,
	): WriteIntent {
		$this->assertCanWrite();
		$schema = $target instanceof RepresentationSchema ? $target : null;
		if ($schema !== null) {
			$schema->assertWritable();
		}

		if ($target === null) {
			if (! is_object($data)) {
				throw new InvalidArgumentException('Session::update($array, $collection) requires a collection or RepresentationSchema.');
			}
			$tracked = $this->representations->getRepresentation($data)
				?? throw new InvalidArgumentException('Untracked DTO requires a collection or RepresentationSchema in Session::update().');
			$rec = $tracked->getRootRecord();
			$col = $this->bindCollection($rec->collection);
			$initialKey = $rec->hasKey() ? $rec->getKey() : null;
			$intent = new WriteIntent(
				$this,
				$col,
				ChangeOperation::Update,
				$data,
				$rec,
				$this->gateway,
				$tracked->getSchema(),
				$initialKey,
				$tracked,
			);
			$this->pending[] = $intent;

			return $intent;
		}

		$col = $this->bindCollection($schema !== null ? $schema->getCollection() : $target);

		$intent = new WriteIntent($this, $col, ChangeOperation::Update, $data, null, $this->gateway, $schema);
		$this->pending[] = $intent;

		return $intent;
	}

	/**
	 * @internal Remove the canceled intent; for a canceled creation ($canceledCreatedRecord !== null),
	 * also discard pending deletes and relations that depend on that new Record (including whole replaces),
	 * preserving independent writes against existing records.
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
		if ($intent->getTargetObject() === null || $intent->isTrackedDtoUpdate()) {
			return;
		}
		$record = $intent->getInternalRecord();
		$this->pendingObjects ??= new WeakMap();
		$this->pendingObjects[$record->getKey() ?? $record] ??= new WeakMap();
		$this->pendingObjects[$record->getKey() ?? $record][$intent] = true;
	}

	/** @internal */
	public function addPendingBulk(PendingBulkWrite $bulk): void
	{
		$this->assertCanWrite();
		$this->pending[] = $bulk;
	}

	/** Schedule individual deletion of an EntityRef, valid WriteIntent, tracked DTO, or Record. */
	/**
	 * @internal Submit a keyed operation claimed by a registered behavior.
	 * @param Key|array<string, mixed>|int|string|float|bool $key
	 * @param array<string, mixed> $values
	 */
	public function perform(CollectionInterface $collection, UnitEnum $permission, Key|array|int|string|float|bool $key, array $values = []): void
	{
		$this->assertCanWrite();
		$collection = $this->bindCollection($collection);
		$operation = $this->access->operationFor($collection, $permission);
		$record = $this->resolveRecord($this->identify($collection, $key));
		$change = ChangeSet::forPermission($record, $operation, $permission)->set(FieldValues::fromPhp($collection, $values, $this->gateway));
		$change->freeze();
		$this->pending[] = $change;
	}

	/** Agenda remo??o individual de um EntityRef, WriteIntent v?lido, DTO rastreado ou Record. */
	public function delete(object $target): void
	{
		$this->assertCanWrite();
		$this->pending[] = $this->resolveRecord($target);
	}

	/**
	 * Ingest a confirmed database row into RecordStore and, when $dto is provided, track its projection
	 * with the shared RepresentationSchema.
	 * Managed loads are closed after batch capture until SQL commit.
	 *
	 * @param array<string, mixed> $row
	 */
	public function load(CollectionInterface $collection, array $row, ?object $dto = null, ?RepresentationSchema $schema = null): Record
	{
		$this->assertCanWrite();
		if ($dto !== null) {
			$schema ??= $this->defaultSchemaFor($collection);
			$schema->assertWritable();
			if ($schema->getCollection() !== $collection) {
				throw new InvalidArgumentException("Schema for '{$schema->getCollectionName()}' cannot attach a record from '{$collection->getName()}'.");
			}
		}
		$this->bindCollection($collection);
		foreach ($row as $name => $_) {
			if (! $collection->hasField($name)) {
				throw new InvalidArgumentException("Unknown field '{$collection->getName()}.{$name}'.");
			}
		}

		$fields = FieldValues::fromPhp($collection, $row, $this->gateway);
		$store = $this->attacher->recordStore;
		if ($dto === null) {
			return $store->ingest($collection, $fields);
		}

		// Validate against this observation before publishing any fields or indexes.
		$source = $store->findUnique($collection, $fields)?->withValues($fields) ?? new Record($collection, initialFields: $fields);
		$view = $this->attacher->prepareRecord($dto, $schema, $source, $row);
		$record = $store->ingest($collection, $fields, $source);
		$this->attacher->tracker->attach($dto, $view->withBindings(sources: [$schema->getRepresentedSourceKey() => $record]));

		return $record;
	}

	/**
	 * Load a relation into RecordStore and optionally record a baseline on the DTO.
	 * Available when no flush writes are awaiting publication.
	 *
	 * @param list<scalar> $ownerKeyValues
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
		$this->assertCanWrite();
		$this->attacher->recordStore->assertUnlocked('Cannot publish reads to the Session while flush writes are unpublished.');
		$this->bindCollection($relation->getRelationPath()->getSource());
		$this->bindCollection(RelationTarget::requireFixed($relation)->getCollection());

		$ownerRecord = $ownerDto === null ? null : $this->attacher->tracker->getRecord($ownerDto);
		if ($ownerDto !== null && $ownerRecord === null) {
			throw new RuntimeException('Owner DTO must be tracked before calling loadRelation().');
		}
		if ($ownerRecord !== null && $ownerRecord->collection !== $relation->getRelationPath()->getSource()) {
			throw new RuntimeException('Owner DTO belongs to a different collection.');
		}
		$names = $relation->getRelationPath()->ownerKeyPairing()->getLeftFields();
		if (! array_is_list($ownerKeyValues) || count($names) !== count($ownerKeyValues)) {
			throw new InvalidArgumentException('Expected the complete, ordered relation key.');
		}
		$ownerKeyValues = array_values(FieldValues::fromPhp($relation->getRelationPath()->getSource(), array_combine($names, $ownerKeyValues), $this->gateway));

		$result = $this->query($relation->getRelationPath()->getSource())->fetchRelationByKey(
			$relation->getName(),
			$ownerKeyValues,
			$ownerRecord?->getKey(),
		);

		return $this->read(function (RecordStore $store) use ($relation, $ownerKeyValues, $result, $ownerDto, $dtoCoverage, $filtered, $orderSpec): array {
			$slices = [];
			$coverage = $result['coverage'];
			if ($coverage !== RelationCoverage::Unknown) {
				$nav = RelationDispatcher::keyNavigationPath($relation);
				if ($nav !== [] && $nav[0]->referenceSide === ReferenceSide::TARGET && $nav[0]->target->hasPrimaryKey()) {
					$slice = new RecordSlice($nav[0]->target, $nav[0]->keys->getRightFields(), $ownerKeyValues);
					if (count($nav) === 1) {
						$members = $result['members'];
					} else {
						$members = [];
						foreach ($result['records'] as $record) {
							if ($record->collection === $nav[0]->target && $slice->matches($record->getFields())) {
								$members[] = $record;
							}
						}
					}
					self::collectSlice($slices, $slice, $coverage, $members);
				}
			}
			$this->mergeRecords($result['records'], $slices);
			$loaded = array_map($store->getCurrent(...), $result['members']);

			if ($ownerDto !== null) {
				$coverage = $filtered ? RelationCoverage::Partial : $result['coverage'];
				if ($dtoCoverage !== null && $dtoCoverage !== RelationCoverage::Full) {
					$coverage = $dtoCoverage;
				}
				$trackedOwner = $this->attacher->tracker->getRepresentation($ownerDto);
				$storesRecords = $trackedOwner === null || ! $trackedOwner->getSchema()->hasRelation($relation->getName());
				$this->attacher->tracker->trackRelation(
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
		});
	}

	/** @return array{members: list<Record>, coverage: RelationCoverage} */
	public function navigate(RelationInterface $relation, Record $owner): array
	{
		$this->bindCollection($relation->getRelationPath()->getSource());
		$this->bindCollection($owner->collection);
		if ($relation instanceof FixedTargetRelationInterface) {
			$this->bindCollection($relation->getCollection());
		}

		return RelationDispatcher::navigate($relation, $this->recordStore->getCurrent($owner), $this->recordStore, $this->services);
	}

	public function ignore(object $dto): void
	{
		$this->assertCanWrite();
		$this->attacher->tracker->ignore($dto);
	}

	/**
	 * Validate session, collection, and cardinality of ALL targets before scheduling (no partial application).
	 *
	 * @internal
	 * @param list<object|int|string|float|bool|array<string, mixed>> $targets
	 */
	public function attachAll(object $owner, string $relation, array $targets): static
	{
		$this->assertCanWrite();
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
	 * Validate session and collection of ALL targets before scheduling (no partial application).
	 *
	 * @internal
	 * @param list<object|int|string|float|bool|array<string, mixed>> $targets
	 */
	public function detachAll(object $owner, string $relation, array $targets): static
	{
		$this->assertCanWrite();
		if ($targets === []) {
			throw new InvalidArgumentException("detach() on relation '{$relation}' requires at least one target.");
		}
		$ownerRec = $this->resolveRecord($owner);
		$relDef = $this->resolveWritableRelation($ownerRec, $relation);

		$resolved = [];
		foreach ($targets as $target) {
			$record = $this->resolveRelationTarget($relDef, $target);
			$occurrence = is_object($target) ? $this->representations->getRepresentation($target)?->getOccurrence() : null;
			$resolved[] = new RelationLink($relation, 'unlink', $record, Origin::User, $occurrence);
		}
		foreach ($resolved as $change) {
			$this->pending[] = ['owner' => $ownerRec, 'change' => $change];
		}

		return $this;
	}

	/** @param list<object|int|string|float|bool|array<string, mixed>> $targets */
	public function replace(object $owner, string $relation, array $targets): static
	{
		$this->assertCanWrite();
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
			new PropertySnapshot($this->gateway),
			$this->pendingObjects[$ownerRec->getKey() ?? $ownerRec] ?? [],
		);

		return $this;
	}

	/**
	 * @internal Used by RelationHandle::set(): requires a singular relation, same session, and matching target collection.
	 * @param object|int|string|float|bool|array<string, mixed> $target
	 */
	public function setSingularRelation(object $owner, string $relation, object|int|string|float|bool|array $target): void
	{
		$this->assertCanWrite();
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
		$this->assertCanWrite();
		$ownerRec = $this->resolveRecord($owner);
		$definition = $this->resolveWritableRelation($ownerRec, $relation);
		if ($definition->getCardinality() === RelationCardinality::SINGLE) {
			// A corrected assignment must supersede its old dependency on retry.
			$this->pending = array_values(array_filter(
				$this->pending,
				static fn ($item): bool => $item instanceof PendingReplacement
					? $ownerRec->getIdentity() !== $item->owner->getIdentity() || $item->relation !== $definition
					: ! is_array($item)
						|| $ownerRec->getIdentity() !== $item['owner']->getIdentity()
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
	 * Run the full attempt lifecycle:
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

		if ($this->recordStore->inAtomic() || $this->attacher->recordStore !== $this->recordStore) {
			throw new LogicException('Cannot flush during an atomic record operation.');
		}
		$this->flushInProgress = true;

		try {
			return $this->flushAttempt($now, $forceRollback);
		} finally {
			$this->flushInProgress = false;
			$this->batchCaptured = false;
		}
	}

	private function assertCanWrite(): void
	{
		if ($this->batchCaptured) {
			throw new LogicException('The flush batch is closed. Schedule work through AfterExecution or queue it after commit.');
		}
		if ($this->executor->isIndeterminate() || $this->reconciliationCorrupted) {
			throw new LogicException('The Session is no longer usable. Open a new Session.');
		}
	}

	private function flushAttempt(?DateTimeImmutable $now, bool $forceRollback): bool
	{
		$this->lastReconciliation = ReconciliationReport::empty();
		$attempt = new Attempt(
			$now ?? new DateTimeImmutable(),
			$this->recordStore,
			$this->access,
			$this->bindCollection(...),
			fn (CollectionInterface $collection, Closure $check) => $this->query($collection)
				->forExecution(new TransactionQueryExecutor($this->queryExecutor, $check)),
		);

		$runtime = null;
		$install = $this->execution->behaviors->writeHookInstaller(
			function () use (&$runtime): DataRuntime {
				return $runtime ??= DataRuntime::fromDatabase($this->database, $this->gateway, services: $this->services)
					->withoutBehaviors();
			},
			$this->execution->user,
			defaults: [FieldGenerators::class => []],
		);
		$hooks = $this->hooks->forAttempt(function (string $name, HookRegistry $hooks) use ($install): array {
			$collection = $this->registry?->resolveCollection($name);

			return $collection === null ? [] : $install($collection, $hooks);
		});

		$readback = new RelationReadback();
		$hooks->on(PlanHook::Plan, fn (ChangeSet $change) => $readback->observe($change, $this->representations));
		$hooks->on(ReportHook::BeforeCommit, fn () => $readback->fetch($this));

		$stage = 'execution';
		/** @var list<WriteIntent|PendingBulkWrite|ChangeSet|Record|PendingReplacement|array{owner: Record, change: RelationLink}> $batch */
		$batch = [];
		$evidence = new SyncObservationSnapshot();
		$sync = new Synchronizer(resolveReference: $attempt->reference(...), gateway: $this->gateway);

		try {
			$this->executor->assertIdleConnection();

			$stage = 'before_flush';
			$beforeHandlers = $hooks->handlersFor(FlushHook::Before);
			HookDispatcher::dispatch($beforeHandlers, [$attempt->getNow()], $attempt);

			$stage = 'sync';
			// Single atomic capture of this attempt's batch, isolating any later writes.
			$batch = $this->pending;
			$this->pending = [];
			$this->batchCaptured = true;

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
				$attempt->participate($cs->getCollection());
				$syncCollections[] = $cs->getCollection()->getName();
			}

			foreach ($syncCollections as $name) {
				$hooks->installFor($name);
			}
			$syncHandlers = $hooks->handlersForAttempt(SyncHook::After, $syncCollections);
			HookDispatcher::dispatch($syncHandlers, [$changeSets], $attempt);

			if ($changeSets === []) {
				$evidence->acceptEquivalent($this->representations);
				foreach ($batch as $item) {
					if ($item instanceof WriteIntent) {
						$item->markCommitted();
					}
				}
				$finishHandlers = $hooks->handlersForAttempt(FinishHook::Finished, $attempt->participatingCollections());
				HookDispatcher::dispatchBestEffort($finishHandlers, [false, null, $attempt->getOutcomes()], $attempt);

				return true;
			}

			$stage = 'planning';
			$attempt->plan($changeSets, $hooks, $this->services, $nestedCreations);
		} catch (Throwable $e) {
			// Pre-transaction failure: release intents for retry, restore the batch, and dispatch Failed + Finished.
			if ($this->batchCaptured) {
				$this->releasePendingBatch($batch);
			}
			$cols = $attempt->participatingCollections();
			HookDispatcher::dispatchBestEffort($hooks->handlersForAttempt(FailureHook::Failed, $cols), [$e, $stage, $attempt->getOutcomes()], $attempt);
			HookDispatcher::dispatchBestEffort($hooks->handlersForAttempt(FinishHook::Finished, $cols), [false, $e, $attempt->getOutcomes()], $attempt);

			throw $e;
		}

		return $this->executor->execute(
			$attempt,
			$forceRollback,
			$hooks,
			$this->services,
			onReconcile: function (PublishedRecordChanges $publication) use ($evidence, $readback): void {
				$evidence->acceptEquivalent($this->representations);
				$this->lastReconciliation = $this->reconciler->reconcile(
					$this->representations,
					$readback,
					$publication,
					$evidence,
				);
			},
			onCommitted: function () use ($batch, $attempt): void {
				$this->batchCaptured = false;
				foreach ($batch as $item) {
					if ($item instanceof WriteIntent) {
						$item->markCommitted($item->getOperation() === ChangeOperation::Create ? $attempt->getResult($item->getInternalRecord()) : null);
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
			if ($target->getOwnerSession() !== $this) {
				throw new InvalidArgumentException('EntityRef/WriteIntent belongs to a different Session.');
			}
			$record = $target->getInternalRecord();
		} else {
			$record = $this->representations->getRecord($target)
				?? throw new RuntimeException('Object is not a tracked representation in this Session.');
		}

		if ($this->recordStore->isDeleted($record)) {
			throw new InvalidArgumentException('Cannot use a deleted record in this Session.');
		}

		return $this->recordStore->getCurrent($record);
	}

	/**
	 * @internal
	 * @param Key|array<string, mixed>|int|string|float|bool $identity
	 */
	public function normalizeKey(CollectionInterface $collection, Key|array|int|string|float|bool $identity): Key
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
		if (! $identity instanceof Key) {
			$key = $collection->getKey(FieldValues::fromPhp($collection, $key->getValues(), $this->gateway));
		}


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

	/** @param object|int|string|float|bool|array<string, mixed> $target */
	private function resolveRelationTarget(RelationInterface $relDef, object|int|string|float|bool|array $target): Record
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

		$key = $this->normalizeKey($targetCol, $target);

		return $this->attacher->recordStore->identify($key);
	}

	/**
	 * @internal Resolve the default RepresentationSchema for a CollectionInterface in this session,
	 * reusing RepresentationSchema::forDefaults().
	 */
	public function defaultSchemaFor(CollectionInterface $definition): RepresentationSchema
	{
		return $this->defaultSchemas[$definition] ??= RepresentationSchema::forDefaults($definition);
	}
}
